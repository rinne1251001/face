<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Exceptions\RequestIdConflict;
use App\Models\Attendance;
use App\Models\CardRead;
use App\Models\Student;
use App\Models\StudentCard;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinOutcome;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinResult;
use App\Services\Checkin\LessonSlot;
use App\Services\Checkin\OccurredAt;
use Carbon\CarbonImmutable;

// 入校証がかざされたあとの、教室のカメラと先生の受付で共通の部分（Camera\MatchController・Teacher\CheckinController）
//   1. 登録されている入校証か → タッチの記録を残す → 使える入校証・生徒か（handle()）
//      顔認証（store）で一緒に送られてくる IDm も、同じ handle() で確かめる（タッチの記録は残さない）
//      同じ request_id のタッチが先に届いていれば、その送り直しか確かめる（違う入校証・端末・受付の方法なら 409）
//   2. 受講者か … 受付ごとに違う（カメラは教室といまの授業、先生は授業と時限で決まる）ので、呼ぶ側で調べる
//   3. 記録済みか（alreadyRecorded()）
//   4. 顔認証へ進む（ready()）
//   返事の文は、どちらの受付でも同じにする（ここにだけ書く）
final class ResolveCardTouch
{
    public function __construct(private readonly CheckinAudit $audit) {}

    /**
     * かざされた入校証の持ち主を調べて、タッチの記録を残す
     *   受付を続けてよいなら持ち主の生徒、断るならその返事（未登録・使用停止中・停止中の生徒）
     *   はじめて読み取った入校証を、ここで登録することはしない（登録は管理者の「入校証の照合・登録」でする）
     *   タッチの記録は、使えない入校証でも残す（だれの入校証が、いつ、どの端末でかざされたか）
     *   同じ request_id の再送では、タッチの記録の行を増やさない（CardRead::recordTouch()）
     *   同じ request_id の行が、別の入校証・別の端末・別の受付の方法のタッチなら 409（RequestIdConflict）
     *     （そのまま進めると、タッチの記録が残らないまま、別の生徒の出席が同じ request_id で作られてしまう。MatchFace と同じ扱い）
     *
     * 顔認証（store）のときは、$requestId・$source・$occurred を渡さない（タッチの記録を残さない）
     *   入校証をかざしたのは card のときで、タッチはそこで記録済み。顔認証のたびに記録すると、
     *   照合ログの画面（入校証）に同じタッチが2回並び、端末にためておいた受付では、届いた時刻のタッチになってしまう
     *   かざしてから顔を写すまでの間に、入校証・生徒が停止されたときは、card と同じ文で断る
     *
     * @param  string  $idm  入校証の IDm（大文字の16進数にそろえたもの）
     * @param  string|null  $requestId  タッチの記録の request_id（null ならタッチの記録を残さない）
     * @param  array{camera_id: int}|array{teacher_id: int}|null  $source  かざされた端末（教室のカメラ、または先生の受付の画面。null ならタッチの記録を残さない）
     * @param  OccurredAt|null  $occurred  かざした時刻（タッチの記録に残す。届いた時刻は created_at に残る）
     * @param  bool  $cardOnly  入校証のみの受付か（このタッチで出席を記録する。タッチの記録に残す）
     *
     * @throws RequestIdConflict
     */
    public function handle(string $idm, ?string $requestId = null, ?array $source = null, ?OccurredAt $occurred = null, bool $cardOnly = false): Student|CheckinReply
    {
        $card = StudentCard::with('student.currentEnrollment.schoolClass')
            ->forIdm($idm)
            ->first();
        $student = $card?->student;

        if ($card === null || $student === null) {
            return CheckinReply::of(
                CheckinResult::UnknownCard,
                '登録されていない入校証です。管理者に登録を依頼してください。',
            );
        }

        if ($requestId !== null && $source !== null && $occurred !== null) {
            $read = CardRead::recordTouch($card, $student->id, $requestId, $source, $occurred, $cardOnly);
            if (! $read->wasRecentlyCreated && ! $read->isSameTouch($card->id, $source, $cardOnly)) {
                $this->audit->requestIdConflict($requestId, $source, $occurred, $student->id);
                throw new RequestIdConflict;
            }
        }

        // 停止中の生徒（卒業・退学など）の入校証でも、名前は返さない（拾った入校証をかざすだけで、持ち主の名前がわからないように）
        if (! $card->is_active || ! $student->is_active) {
            return CheckinReply::of(
                CheckinResult::CardInactive,
                $card->is_active ? 'この入校証の生徒は停止中のため、受け付けできません。' : '使用停止中の入校証です。',
            );
        }

        return $student;
    }

    /**
     * 同じ request_id のタッチが、すでにこの端末から届いていれば、その記録（なければ null）
     *   返事だけが回線で失われて、端末が送り直したタッチ。最初のタッチは受け付けてよいと確かめたあとで記録しているので、
     *   そのあとで一時停止・受付の方法の切り替えがあっても、最初のタッチと同じ扱いにする（Camera\MatchController::card()）
     *   判定にも、最初のタッチで決めた時刻を使う（CheckinTime::resent()。先生の受付も同じ）
     *   別の入校証・別の端末のタッチなら null（そのまま進めると、handle() が 409 にする）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}  $source
     */
    public function firstTouch(string $requestId, array $source, string $idm): ?CardRead
    {
        $read = CardRead::query()->with('card')->where('request_id', $requestId)->first();

        return $read !== null && $read->card?->hasIdm($idm) === true && $read->isFrom($source) ? $read : null;
    }

    /**
     * この生徒が、どの授業も記録済みなら、その返事（記録済み。顔認証はしない）。まだ記録していない授業があれば null
     *   その日の記録を、SQL 1回でまとめて読む（授業 × 時限ごとには読まない）
     *
     * @param  list<LessonSlot>  $slots  いま受け付けている授業（カメラは受付時間が重なると2つ以上、先生は1つ）
     */
    public function alreadyRecorded(Student $student, array $slots, CarbonImmutable $at): ?CheckinReply
    {
        if ($slots === []) {
            return null;
        }

        $recorded = $this->recordedFor($student, $slots, $at);

        return count($recorded) === count($slots)
            ? CheckinResponse::from(new CheckinOutcome($student, [], $recorded))
            : null;
    }

    // 顔認証へ進むときの返事（入校証の持ち主の名前を出して、カメラの正面に立ってもらう）
    public function ready(Student $student): CheckinReply
    {
        return CheckinReply::of(
            CheckinResult::Ready,
            "{$student->name} さんの入校証です。カメラの正面に立ってください。",
            $student,
        );
    }

    /**
     * 記録済みの出席（授業と、その出席記録の組）
     *   授業ID・時限をまとめて whereIn で読み、「授業ID-時限」で引く（授業ごと・時限ごとに SQL を出さない）
     *   whereIn どうしの組み合わせで、ほかの授業の時限の記録も読むことがあるが、「授業ID-時限」で引くので混ざらない
     *   一意の索引（student_id, subject_id, date, period）で探せる
     *
     * @param  list<LessonSlot>  $slots
     * @return list<array{slot: LessonSlot, attendance: Attendance}>
     */
    private function recordedFor(Student $student, array $slots, CarbonImmutable $at): array
    {
        $attendances = Attendance::query()
            ->where('student_id', $student->id)
            ->where('date', $at->toDateString())
            ->whereIn('subject_id', array_values(array_unique(array_map(static fn (LessonSlot $slot): int => $slot->subject->id, $slots))))
            ->whereIn('period', array_values(array_unique(array_map(static fn (LessonSlot $slot): int => $slot->period, $slots))))
            ->get()
            ->keyBy(static fn (Attendance $attendance): string => "{$attendance->subject_id}-{$attendance->period}");

        $recorded = [];
        foreach ($slots as $slot) {
            $attendance = $attendances->get("{$slot->subject->id}-{$slot->period}");
            if ($attendance !== null) {
                $recorded[] = ['slot' => $slot, 'attendance' => $attendance];
            }
        }

        return $recorded;
    }
}
