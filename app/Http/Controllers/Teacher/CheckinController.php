<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Actions\Checkin\FaceMatchStatus;
use App\Actions\Checkin\MatchFace;
use App\Actions\Checkin\RecordAttendance;
use App\Actions\Checkin\ResolveCardTouch;
use App\Enums\AttendanceMethod;
use App\Http\Controllers\Concerns\AnswersCheckin;
use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Controller;
use App\Http\Requests\Checkin\ChallengeBatchRequest;
use App\Http\Requests\Teacher\TeacherCardRequest;
use App\Http\Requests\Teacher\TeacherCheckinRequest;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinResult;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\LessonGate;
use App\Services\Checkin\LessonSlot;
use App\Services\Checkin\OccurredAt;
use App\Services\Checkin\SubjectLessonCache;
use App\Services\CheckinWindow;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceLookalikes;
use App\Services\LessonRoster;
use App\Services\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

// 出席受付（記録するのは今日の日付だけ）
// 流れ：入校証をかざす（card）→ 画面に持ち主の名前を出す → 顔認証で本人か確かめて記録する（store）
// 入校証を使わない受付（顔認証だけ）のときは、store だけが呼ばれる
// 顔認証をしない受付（入校証だけ）のときは、card だけが呼ばれ、card でそのまま記録する（card_only）
// 出席・遅刻の判定に使う時刻は、1回の受付で1つだけ（CheckinTime が決める $occurred->at）。カメラの受付と同じ
//   届くのが遅すぎた打刻（max_delayed_seconds を超えた・別の日）は expired で断る。届いた時刻の時限には記録しない（CheckinTime）
//   closed を返すのは、その打刻の時刻が受付時間の外のとき（その場の送信なら、届いた時刻でも外のとき。OccurredAt::within()）
// 送り直し（返事だけが回線で失われた）は、最初の送信で決めた時刻で判定する（CheckinTime::resent()。カメラの受付と同じ）
// 記録しないで断った受付は、受付の監査ログに残す（answer()。AnswersCheckin・CheckinAudit::refused()）
// 入力のチェックは TeacherCardRequest（card）と TeacherCheckinRequest（store）
//   その日のその時限にこの授業があるかは、入力のチェックではなく、ここで $occurred->at（判定に使う時刻）の日で確かめる（gate()）
//   入力のチェックで断ると 422 になり、端末にためておいた受付は送り直されずに捨てられて、先生にも伝わらないため
//   （受付のあとで授業変更が入ったときなど）。ここで断れば、ほかの「記録しなかった」返事と同じく、端末の一覧に残る
// 入校証の持ち主・記録済みか・顔認証へ進む返事は、カメラの受付と共通の ResolveCardTouch（App\Actions\Checkin）
// 担当の授業かは、ルートの ->can('takeAttendance', 'subject')（SubjectPolicy）で確かめる
// なりすまし対策・使い捨ての値・照合・照合ログは、カメラの受付と共通の MatchFace（App\Actions\Checkin）
//   照合の相手は、この授業の受講者と、そのそっくりさん（FaceLookalikes）だけ。全校では探さない
// 今日の時限とクラスは SubjectLessonCache から読む（受付のたびに、受講生全員と在籍を読まない）
// この生徒がこの時限にこの授業を受けるか（受講者・休学中か・クラスの授業変更）と、受講者の一覧・人数は LessonRoster で決める
//   （出席一覧の表・教室のカメラの受付と同じ判定。受講生とクラスもキャッシュから読む）
//   その日のその時限に授業があるか・受けるか・その返事は、出席URLの受付と共通の LessonGate
// request_id は必須（ReadsCheckinMeta）。記録した出席・タッチの記録には、受付をした先生（recorded_by_teacher_id）も残す（監査のため）
class CheckinController extends Controller
{
    use AnswersCheckin; // answer()（返事を JSON にする。断った受付は監査ログに残す）
    use CurrentTeacher; // currentTeacher()（ログイン中の教師。ルートの auth:teacher で確かめ済み）

    public function __construct(
        private readonly CheckinTime $checkinTime,
        private readonly SubjectLessonCache $subjectLessons,
        private readonly FaceLookalikes $lookalikes, // 顔が似ている生徒どうしの紐づけ（照合の候補に足す）
        private readonly LessonRoster $roster,       // この時限にこの授業を受ける生徒（受付の画面の人数）
        private readonly LessonGate $lessonGate,     // 授業があるか・受けるか（出席URLの受付と共通）
        private readonly CheckinAudit $audit,        // 受付の監査ログ（断った受付・発行できなかった使い捨ての値）
    ) {}

    // 受付の画面（カメラと、入校証リーダー）
    //   今日・受付時間・記録済みの人数・端末に渡すサーバーの時刻は、すべて1回だけ取った「今」（$now）で決める
    public function show(Request $request, Subject $subject, SchoolCalendar $calendar, ChallengeIssuer $issuer): View
    {
        $now = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る（受付の記録と同じ時計：CheckinTime）
        $today = $now->startOfDay();
        $period = $subject->periodOrFirst($request->query('period'), $today); // ?period=数字 で何限の受付かを指定
        $periodsToday = $this->subjectLessons->periodsOn($subject, $today);

        return view('teacher.subjects.checkin', [
            'subject' => $subject,
            'today' => $today,
            'period' => $period, // ← これがないと受付画面が「Undefined variable $period」になる
            'window' => CheckinWindow::for($today, $period), // 受付時間（出席・遅刻になる時刻）
            'periods' => $subject->periodsFor($today), // 切り替えられる時限
            'wrongDay' => $periodsToday === [], // 今日はこの授業がない（祝日・休校・曜日違い）
            'dayNote' => $calendar->dayNote($today),            // 例：祝日（文化の日）
            // 受講者の人数（LessonRoster。受付で受け付ける生徒と同じ数え方）
            //   この時限に授業があれば、この時限を受ける生徒（クラスの授業変更で受けないクラスの生徒と、休学中・退学済みの生徒は数えない）
            //   今日この時限に授業がなければ（祝日・休校・曜日違い）、その日に通っている受講生全員
            'studentCount' => count(in_array($period, $periodsToday, true)
                ? $this->roster->takersOn($subject, $today, $period)
                : $this->roster->studentsOn($subject, $today)),
            'recordedCount' => $this->recordedCount($subject, $period, $today),
            'challengePool' => $issuer->poolSize(), // 使い捨ての値を、端末に何個までためておくか
            // サーバーの現在時刻（UNIX時刻のミリ秒）。端末が自分の時計とのずれを知るために使う（教室のカメラの lessons() の server_time_ms と同じ）
            'serverTimeMs' => $now->getTimestampMs(),
        ]);
    }

    // 顔認証で使う使い捨ての値と、求める動作をまとめて発行する（端末は回線が切れても使えるよう、先にもらっておく）
    //   返事が届かずに送り直されたら（同じ batch_id）、前と同じ値を返す
    //   上限に届いて発行できなければ、理由を返事（reason・message）と受付の監査ログに出す
    // 画面を開いたときに呼ばれるので、返事を返したあとで照合の準備もする（prepareFaces()。画面は待たない）
    public function challenges(ChallengeBatchRequest $request, Subject $subject, ChallengeIssuer $issuer, FaceIndex $faceIndex): JsonResponse
    {
        $source = ['teacher_id' => $this->currentTeacher($request)->id]; // ルートの auth:teacher と ->can() で確かめ済み
        defer(fn () => $this->prepareFaces($subject, $faceIndex));

        // まだ使われていない値は、このログインの分だけを数える（ログアウトとログインを繰り返しても、もらえなくならないように）
        $batch = $issuer->issue($source, $issuer->loginKey($request->session(), 'teacher'), $this->checkinTime->now(), batchId: $request->batchId());
        if ($batch->limitReached) {
            $this->audit->challengeLimitReached($source, $batch->unused, $request->ip());
        }

        return response()->json(['enabled' => $issuer->enabled()] + $batch->toResponse());
    }

    // 入校証がかざされたとき：持ち主を調べて、顔認証に進めるかを返す（出席はまだ記録しない）
    // 入校証のみの受付（card_only が true）のときは、顔認証をしないで、ここで出席を記録する
    public function card(TeacherCardRequest $request, Subject $subject, RecordAttendance $record, ResolveCardTouch $resolveCard): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る

        $teacher = $this->currentTeacher($request); // ルートの auth:teacher と ->can() で確かめ済み
        $source = ['teacher_id' => $teacher->id]; // 記録した端末（出席・タッチの記録に残す）
        // 打刻が起きた時刻（届くのが遅すぎたものは、期限切れの印が付く）
        $captured = $this->checkinTime->resolve($request->capturedAt(), $receivedAt, $request->sentAt());
        $answer = fn (CheckinReply $reply, ?Student $student = null): JsonResponse => $this->answer($reply, $request->requestId(), $source, $captured, $student, $request->ip());

        $slot = $this->slotFor($subject, $request->period(), $receivedAt);

        // 0. 受付時間か・その日のその時限にこの授業があるか（どちらかでなければ、顔認証に進ませない。入校証のみのときも記録しない）
        //    最初のタッチがすでに届いていれば、最初のタッチで決めた時刻で確かめる
        $firstTouch = $resolveCard->firstTouch($request->requestId(), $source, $request->idm());
        [$stopped, $occurred] = $this->gate($subject, $slot, $this->checkinTime->resent($captured, $firstTouch));
        if ($stopped !== null) {
            return $answer($stopped);
        }

        // 1. 登録されている入校証か → タッチの記録を残す（どの先生の受付でかざされたか・入校証のみの受付か）
        //    → 使える入校証・生徒か（カメラの受付と同じ）
        //    同じ request_id が、別の入校証・別の端末・別の受付の方法のタッチで使われていたら 409
        $student = $resolveCard->handle($request->idm(), $request->requestId(), $source, $occurred, cardOnly: $request->cardOnly());
        if ($student instanceof CheckinReply) {
            return $answer($student);
        }

        // 2. この授業（この時限）の受講者か（受講者でなければ、顔認証には進まない）
        $notEnrolled = $this->notEnrolled($subject, $student, $slot->period, $occurred);
        if ($notEnrolled !== null) {
            return $answer($notEnrolled, $student);
        }

        // 3. 入校証のみの受付なら、顔認証をしないで、ここで記録する（記録の方法は card）
        //    「記録済みか」の確認より先に置く。同じ request_id の再送は「記録しました」のまま返る
        if ($request->cardOnly()) {
            $outcome = $record->handle($student, [$slot], AttendanceMethod::Card, $occurred, $request->requestId(), $source);

            return $answer(CheckinResponse::from($outcome)->with([
                'recorded_count' => $this->recordedCount($subject, $slot->period, $occurred->at),
            ]), $student);
        }

        // 4. 今日のこの時限にすでに記録があれば、顔認証はしない
        $already = $resolveCard->alreadyRecorded($student, [$slot], $occurred->at);
        if ($already !== null) {
            return $answer($already, $student);
        }

        // 5. 顔認証へ進む
        return $answer($resolveCard->ready($student), $student);
    }

    // 顔の特徴量を受け取り、照合して出席を記録する（カメラの受付と同じ部品を使う）
    // 入校証をかざしたあとの顔認証では、その入校証の IDm も一緒に送られてくる（顔が入校証の持ち主と同じときだけ記録する）
    public function store(TeacherCheckinRequest $request, Subject $subject, MatchFace $matchFace, RecordAttendance $record, ResolveCardTouch $resolveCard): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る

        $teacher = $this->currentTeacher($request); // ルートの auth:teacher と ->can() で確かめ済み
        $source = ['teacher_id' => $teacher->id]; // だれの受付か（照合ログ・出席の記録に残す）
        // 打刻が起きた時刻（届くのが遅すぎたものは、期限切れの印が付く）
        $captured = $this->checkinTime->resolve($request->capturedAt(), $receivedAt, $request->sentAt());
        $answer = fn (CheckinReply $reply, ?Student $student = null): JsonResponse => $this->answer($reply, $request->requestId(), $source, $captured, $student, $request->ip());

        $slot = $this->slotFor($subject, $request->period(), $receivedAt);

        // 0. 受付時間か・その日のその時限にこの授業があるか（判定する時刻は $occurred->at の1つだけ。照合する前に止める）
        //    最初の送信がすでに届いていれば、最初の送信で決めた時刻で確かめる
        $first = $matchFace->firstLog($request->requestId(), $source);
        [$stopped, $occurred] = $this->gate($subject, $slot, $this->checkinTime->resent($captured, $first));
        if ($stopped !== null) {
            return $answer($stopped);
        }

        // 1. 入校証の持ち主（入校証を使わない受付のときは null）
        //    card と同じ ResolveCardTouch::handle() で確かめる（返す文も同じ。カメラの受付とも同じ）
        //    タッチの記録は card のときに残しているので、ここでは request_id・端末を渡さない（記録を増やさない）
        $cardStudent = null;
        $idm = $request->idm();
        if ($idm !== null) {
            $owner = $resolveCard->handle($idm);
            if ($owner instanceof CheckinReply) {
                return $answer($owner);
            }
            $cardStudent = $owner;
        }

        // 2. 入校証の持ち主が、この授業・この時限の受講者か（照合する前に断る。card で確かめ済みなので、ふつうは来ない）
        if ($cardStudent !== null) {
            $notEnrolled = $this->notEnrolled($subject, $cardStudent, $slot->period, $occurred);
            if ($notEnrolled !== null) {
                return $answer($notEnrolled, $cardStudent);
            }
        }

        // 3. 使い捨ての値 → なりすまし対策 → 照合 → 使い回しの検知 → 照合ログ（MatchFace）
        //    候補は、この授業の受講者と、そのそっくりさん（受講者でないそっくりさんを、受講者のだれかとして記録しないため）
        //    入校証あり → 持ち主の写真と、ほかの候補の写真を比べる ／ 入校証なし → 候補の中だけで照合する（全校では探さない）
        //    なりすましで断ったときも、だれの入校証で試されたかを残すため、照合ログは書く
        $candidates = $this->lookalikes->withLookalikes($this->rosterIds($subject, $occurred->at));
        $match = $matchFace->handle(
            $request->faceSubmission(),
            $cardStudent,
            $cardStudent !== null ? array_values(array_diff($candidates, [$cardStudent->id])) : $candidates,
            $source,
            $first === null ? $occurred : $captured, // 送り直しの期限は、この送信が届いた時刻で確かめる（MatchFace::firstLog()）
        );
        if ($match->status !== FaceMatchStatus::Matched || $match->student === null) {
            return $answer(CheckinResponse::rejected($match, $cardStudent), $cardStudent);
        }
        $student = $match->student;

        // 4. 入校証なしで一致した生徒が、この授業・この時限の受講者か（受講者でないそっくりさん・授業変更で受けないクラスの生徒）
        if ($cardStudent === null) {
            $notEnrolled = $this->notEnrolled($subject, $student, $slot->period, $occurred);
            if ($notEnrolled !== null) {
                return $answer($notEnrolled, $student);
            }
        }

        // 5. 記録（再送は「記録しました」、別の受付で記録済みなら「記録済み」、境目をまたいだら closed）
        $outcome = $record->handle(
            $student,
            [$slot],
            $cardStudent !== null ? AttendanceMethod::CardFace : AttendanceMethod::Face,
            $occurred,
            $request->requestId(),
            $source,
            $match->log?->id,
        );

        return $answer(CheckinResponse::from($outcome)->with([
            'recorded_count' => $this->recordedCount($subject, $slot->period, $occurred->at),
        ]), $student);
    }

    private function slotFor(Subject $subject, int $period, CarbonImmutable $at): LessonSlot
    {
        return new LessonSlot($subject, $period, CheckinWindow::for($at->startOfDay(), $period));
    }

    // この授業の受講者（照合の候補は、これにそっくりさんを足したもの）。その日に休学中・退学済みの生徒は入れない
    //   LessonRoster のキャッシュから読む（受付のたびに受講生の SQL を出さない。LessonGate::rosterIds()）
    /** @return list<int> */
    private function rosterIds(Subject $subject, CarbonImmutable $at): array
    {
        return $this->lessonGate->rosterIds($subject, $at);
    }

    // 照合の準備（challenges() の返事を返したあと）
    //   1. 写真が変わっていれば、そっくりさんの紐づけを計算し直す（変わった生徒の分だけ。FaceLookalikes::refreshAfterCheckin()）
    //      授業の時間帯（登校の受付と重なる時間）と、全員分が必要なときは、ここでは計算せずにジョブ・コマンドにまわす
    //   2. この授業の候補（受講者とそのそっくりさん）の特徴量を、メモリ（APCu）に置いておく
    //   失敗しても受付は止めない（記録して、次に呼ばれたときにやり直す）
    private function prepareFaces(Subject $subject, FaceIndex $faceIndex): void
    {
        try {
            $now = $this->checkinTime->now();
            $this->lookalikes->refreshAfterCheckin($now);
            $faceIndex->warmCandidates($this->lookalikes->withLookalikes($this->rosterIds($subject, $now)));
        } catch (Throwable $e) {
            report($e);
        }
    }

    // その日・その時限に記録済みの人数（画面の「◯ / ◯人」）
    private function recordedCount(Subject $subject, int $period, CarbonImmutable $at): int
    {
        return $subject->attendances()
            ->where('date', $at->toDateString())
            ->where('period', $period)
            ->count();
    }

    // 受け付けてよいか。受け付けないときは返事、受け付けるときは判定に使う時刻（決め直したもの）
    //   1. 届くのが遅すぎた打刻（期限切れ）でないか（いまの時限の打刻として扱わない）
    //   2. 受付時間の中か（その場の送信なら、端末の時刻で外でも、サーバーに届いた時刻で中なら、届いた時刻で受け付ける。OccurredAt::within()）
    //   3. $occurred->at の日の、その時限に、この授業があるか（祝日・休校・授業の期間の外・全クラスが授業変更でやめた時限なら、ない）
    //      時刻は CheckinTime（PSR の Clock）から取ったものだけを使う（入力のチェックで CarbonImmutable::now() を使わない）
    //   どれで断るときも 200 の expired・closed（端末は送り直さず、「記録されなかった受付」の一覧に残す）
    //   受け付けないときの2つ目は、決め直す前の時刻（使わない）
    /** @return array{0: CheckinReply|null, 1: OccurredAt} */
    private function gate(Subject $subject, LessonSlot $slot, OccurredAt $occurred): array
    {
        if ($occurred->expired) {
            return [CheckinReply::expired(), $occurred];
        }

        $within = $occurred->within(static fn (CarbonImmutable $at): bool => $slot->window->isOpenAt($at));
        if ($within === null) {
            return [$this->closed($slot, $occurred), $occurred];
        }

        if (! $this->lessonGate->hasLesson($subject, $within->at, $slot->period)) {
            return [LessonGate::noLessonReply("今日の{$slot->period}限", '出席は記録できません。'), $occurred];
        }

        return [null, $within];
    }

    // 受付時間の外のときの返事（打刻の時刻でも、その場の送信ならサーバーに届いた時刻でも外だった）
    private function closed(LessonSlot $slot, OccurredAt $occurred): CheckinReply
    {
        $message = $slot->window->hasOpened($occurred->receivedAt)
            ? "{$slot->period}限の受付は終わりました（{$slot->window->closesAt->format('G:i')}まで）。出席一覧から手動で登録してください。"
            : "{$slot->period}限の受付は {$slot->window->opensAt->format('G:i')} からです。";

        return CheckinReply::of(CheckinResult::Closed, $message);
    }

    // この生徒が、この授業のこの時限を受けないときは、その返事（受けるなら null）
    //   日付は、ほかの判定と同じ $occurred->at（判定に使う時刻を1つにそろえる）
    //   返事には、生徒の名前・クラスも、受けない理由も入れない（LessonGate::notEnrolledReply()。出席URLの受付と同じ文）
    //     （入校証＋顔認証で顔が一致しないときは、MatchFace が mismatch を返すので、ここには来ない）
    private function notEnrolled(Subject $subject, Student $student, int $period, OccurredAt $occurred): ?CheckinReply
    {
        // 受講者でない・その日に休学中か退学済み・クラスの授業変更でこの時限を受けないクラス（LessonRoster::takes()）
        return $this->lessonGate->takes($student, $subject, $occurred->at, $period) ? null : LessonGate::notEnrolledReply();
    }
}
