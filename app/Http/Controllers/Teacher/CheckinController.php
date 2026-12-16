<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Actions\Checkin\FaceMatchStatus;
use App\Actions\Checkin\MatchFace;
use App\Actions\Checkin\RecordAttendance;
use App\Actions\Checkin\ResolveCardTouch;
use App\Enums\AttendanceMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\TeacherCardRequest;
use App\Http\Requests\Teacher\TeacherCheckinRequest;
use App\Http\Resources\CheckinResource;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinResult;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\LessonSlot;
use App\Services\Checkin\OccurredAt;
use App\Services\Checkin\SubjectLessonCache;
use App\Services\CheckinWindow;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceLookalikes;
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
//   closed を返すのは、端末の時刻でもサーバーに届いた時刻でも受付時間の外のときだけ（OccurredAt::within()）
// 入力のチェックは TeacherCardRequest（card）と TeacherCheckinRequest（store）
//   その日のその時限にこの授業があるかは、入力のチェックではなく、ここで $occurred->at（判定に使う時刻）の日で確かめる（gate()）
//   入力のチェックで断ると 422 になり、端末にためておいた受付は送り直されずに捨てられて、先生にも伝わらないため
//   （受付のあとで授業変更が入ったときなど）。ここで断れば、ほかの「記録しなかった」返事と同じく、端末の一覧に残る
// 入校証の持ち主・記録済みか・顔認証へ進む返事は、カメラの受付と共通の ResolveCardTouch（App\Actions\Checkin）
// 担当の授業かは、ルートの ->can('takeAttendance', 'subject')（SubjectPolicy）で確かめる
// なりすまし対策・使い捨ての値・照合・照合ログは、カメラの受付と共通の MatchFace（App\Actions\Checkin）
//   照合の相手は、この授業の受講者と、そのそっくりさん（FaceLookalikes）だけ。全校では探さない
// 今日の時限とクラスは SubjectLessonCache から読む（受付のたびに、受講生全員と在籍を読まない）
// request_id は必須（ReadsCheckinMeta）。記録した出席・タッチの記録には、受付をした先生（recorded_by_teacher_id）も残す（監査のため）
class CheckinController extends Controller
{
    public function __construct(
        private readonly CheckinTime $checkinTime,
        private readonly SubjectLessonCache $subjectLessons,
        private readonly FaceLookalikes $lookalikes, // 顔が似ている生徒どうしの紐づけ（照合の候補に足す）
    ) {}

    // 受付の画面（カメラと、入校証リーダー）
    //   今日・受付時間・記録済みの人数・端末に渡すサーバーの時刻は、すべて1回だけ取った「今」（$now）で決める
    public function show(Request $request, Subject $subject, SchoolCalendar $calendar, ChallengeIssuer $issuer): View
    {
        $now = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る（受付の記録と同じ時計：CheckinTime）
        $today = $now->startOfDay();
        $period = $subject->periodOrFirst($request->query('period'), $today); // ?period=数字 で何限の受付かを指定
        // この時限にこの授業を受けるクラス（クラスごとの授業変更を反映。今日この授業がなければ空）
        $periodsToday = $this->subjectLessons->periodsOn($subject, $today);
        $classIds = $periodsToday !== [] ? $this->subjectLessons->classIdsOn($subject, $today, $period) : [];

        return view('teacher.subjects.checkin', [
            'subject' => $subject,
            'today' => $today,
            'period' => $period, // ← これがないと受付画面が「Undefined variable $period」になる
            'window' => CheckinWindow::for($today, $period), // 受付時間（出席・遅刻になる時刻）
            'periods' => $subject->periodsFor($today), // 切り替えられる時限
            'wrongDay' => $periodsToday === [], // 今日はこの授業がない（祝日・休校・曜日違い）
            'dayNote' => $calendar->dayNote($today),            // 例：祝日（文化の日）
            // 受講者の人数（クラスの授業変更で、この時限に受けないクラスの生徒と、休学中・退学済みの生徒は数えない。クラスが未定の生徒は数える）
            'studentCount' => $classIds !== []
                ? $subject->students()
                    ->whereHas('enrollments', fn ($e) => $e
                        ->where('academic_year_id', $subject->academic_year_id)
                        ->where(fn ($e) => $e->whereIn('school_class_id', $classIds)->orWhereNull('school_class_id')))
                    ->attendingOn($today)
                    ->count()
                : $subject->students()->attendingOn($today)->count(),
            'recordedCount' => $this->recordedCount($subject, $period, $today),
            'challengePool' => $issuer->poolSize(), // 使い捨ての値を、端末に何個までためておくか
            // サーバーの現在時刻（UNIX時刻のミリ秒）。端末が自分の時計とのずれを知るために使う（教室のカメラの lessons() の server_time_ms と同じ）
            'serverTimeMs' => $now->getTimestampMs(),
        ]);
    }

    // 顔認証で使う使い捨ての値と、求める動作をまとめて発行する（端末は回線が切れても使えるよう、先にもらっておく）
    // 画面を開いたときに呼ばれるので、返事を返したあとで照合の準備もする（prepareFaces()。画面は待たない）
    public function challenges(Request $request, Subject $subject, ChallengeIssuer $issuer, FaceIndex $faceIndex): JsonResponse
    {
        /** @var Teacher $teacher ルートの auth:teacher と ->can() で確かめ済み */
        $teacher = $request->user('teacher');
        defer(fn () => $this->prepareFaces($subject, $faceIndex));

        return response()->json([
            'enabled' => $issuer->enabled(),
            // まだ使われていない値は、このログインの分だけを数える（ログアウトとログインを繰り返しても、もらえなくならないように）
            'challenges' => $issuer->issue(
                ['teacher_id' => $teacher->id],
                $issuer->loginKey($request->session(), 'teacher'),
                $this->checkinTime->now(),
            ),
        ]);
    }

    // 入校証がかざされたとき：持ち主を調べて、顔認証に進めるかを返す（出席はまだ記録しない）
    // 入校証のみの受付（card_only が true）のときは、顔認証をしないで、ここで出席を記録する
    public function card(TeacherCardRequest $request, Subject $subject, RecordAttendance $record, ResolveCardTouch $resolveCard): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る

        /** @var Teacher $teacher ルートの auth:teacher と ->can() で確かめ済み */
        $teacher = $request->user('teacher');
        $source = ['teacher_id' => $teacher->id]; // 記録した端末（出席・タッチの記録に残す）

        $slot = $this->slotFor($subject, $request->period(), $receivedAt);

        // 0. 受付時間か・その日のその時限にこの授業があるか（どちらかでなければ、顔認証に進ませない。入校証のみのときも記録しない）
        [$stopped, $occurred] = $this->gate($subject, $slot, $request->capturedAt(), $receivedAt);
        if ($stopped !== null) {
            return $stopped;
        }

        // 1. 登録されている入校証か → タッチの記録を残す（どの先生の受付でかざされたか）→ 使える入校証・生徒か（カメラの受付と同じ）
        $student = $resolveCard->handle($request->idm(), $request->requestId(), $source);
        if ($student instanceof CheckinReply) {
            return CheckinResource::reply($student);
        }

        // 2. この授業（この時限）の受講者か（受講者でなければ、顔認証には進まない）
        $notEnrolled = $this->notEnrolled($subject, $student, $slot->period, $occurred);
        if ($notEnrolled !== null) {
            return CheckinResource::reply($notEnrolled);
        }

        // 3. 入校証のみの受付なら、顔認証をしないで、ここで記録する（記録の方法は card）
        //    「記録済みか」の確認より先に置く。同じ request_id の再送は「記録しました」のまま返る
        if ($request->cardOnly()) {
            $outcome = $record->handle($student, [$slot], AttendanceMethod::Card, $occurred, $request->requestId(), $source);

            return CheckinResource::reply(CheckinResponse::from($outcome)->with([
                'recorded_count' => $this->recordedCount($subject, $slot->period, $occurred->at),
            ]));
        }

        // 4. 今日のこの時限にすでに記録があれば、顔認証はしない
        $already = $resolveCard->alreadyRecorded($student, [$slot], $occurred->at);
        if ($already !== null) {
            return CheckinResource::reply($already);
        }

        // 5. 顔認証へ進む
        return CheckinResource::reply($resolveCard->ready($student));
    }

    // 顔の特徴量を受け取り、照合して出席を記録する（カメラの受付と同じ部品を使う）
    // 入校証をかざしたあとの顔認証では、その入校証の IDm も一緒に送られてくる（顔が入校証の持ち主と同じときだけ記録する）
    public function store(TeacherCheckinRequest $request, Subject $subject, MatchFace $matchFace, RecordAttendance $record): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る

        /** @var Teacher $teacher ルートの auth:teacher と ->can() で確かめ済み */
        $teacher = $request->user('teacher');
        $source = ['teacher_id' => $teacher->id]; // だれの受付か（照合ログ・出席の記録に残す）

        $slot = $this->slotFor($subject, $request->period(), $receivedAt);

        // 0. 受付時間か・その日のその時限にこの授業があるか（判定する時刻は $occurred->at の1つだけ。照合する前に止める）
        [$stopped, $occurred] = $this->gate($subject, $slot, $request->capturedAt(), $receivedAt);
        if ($stopped !== null) {
            return $stopped;
        }

        // 1. 入校証の持ち主（入校証を使わない受付のときは null）
        $cardStudent = null;
        $idm = $request->idm();
        if ($idm !== null) {
            $cardStudent = StudentCard::usable()->where('idm', $idm)->first()?->student;
            if ($cardStudent === null || ! $cardStudent->is_active) {
                return CheckinResource::reply(CheckinReply::of(CheckinResult::UnknownCard, '登録されていない（または使えない）入校証です。'));
            }
        }

        // 2. 入校証の持ち主が、この授業・この時限の受講者か（照合する前に断る。card で確かめ済みなので、ふつうは来ない）
        if ($cardStudent !== null) {
            $notEnrolled = $this->notEnrolled($subject, $cardStudent, $slot->period, $occurred);
            if ($notEnrolled !== null) {
                return CheckinResource::reply($notEnrolled);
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
            $occurred,
        );
        if ($match->status !== FaceMatchStatus::Matched || $match->student === null) {
            return CheckinResource::reply(CheckinResponse::rejected($match, $cardStudent));
        }
        $student = $match->student;

        // 4. 入校証なしで一致した生徒が、この授業・この時限の受講者か（受講者でないそっくりさん・授業変更で受けないクラスの生徒）
        if ($cardStudent === null) {
            $notEnrolled = $this->notEnrolled($subject, $student, $slot->period, $occurred);
            if ($notEnrolled !== null) {
                return CheckinResource::reply($notEnrolled);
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

        return CheckinResource::reply(CheckinResponse::from($outcome)->with([
            'recorded_count' => $this->recordedCount($subject, $slot->period, $occurred->at),
        ]));
    }

    private function slotFor(Subject $subject, int $period, CarbonImmutable $at): LessonSlot
    {
        return new LessonSlot($subject, $period, CheckinWindow::for($at->startOfDay(), $period));
    }

    // この授業の受講者（照合の候補は、これにそっくりさんを足したもの）。その日に休学中・退学済みの生徒は入れない
    /** @return list<int> */
    private function rosterIds(Subject $subject, CarbonImmutable $at): array
    {
        return array_values($subject->students()
            ->attendingOn($at)
            ->pluck('students.id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    // 照合の準備（challenges() の返事を返したあと）
    //   1. 写真が変わっていれば、そっくりさんの紐づけを計算し直す（変わった生徒の分だけ。全員分が必要なときは、
    //      ここでは計算せずにジョブ・コマンドにまわす。FaceLookalikes::refreshIfStale(allowFullRebuild: false)）
    //   2. この授業の候補（受講者とそのそっくりさん）の特徴量を、メモリ（APCu）に置いておく
    //   失敗しても受付は止めない（記録して、次に呼ばれたときにやり直す）
    private function prepareFaces(Subject $subject, FaceIndex $faceIndex): void
    {
        try {
            $this->lookalikes->refreshIfStale(allowFullRebuild: false);
            $faceIndex->warmCandidates($this->lookalikes->withLookalikes($this->rosterIds($subject, $this->checkinTime->now())));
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
    //   1. 受付時間の中か（端末の時刻で外でも、サーバーに届いた時刻で中なら、届いた時刻で受け付ける。OccurredAt::within()）
    //   2. $occurred->at の日の、その時限に、この授業があるか（祝日・休校・授業の期間の外・全クラスが授業変更でやめた時限なら、ない）
    //      時刻は CheckinTime（PSR の Clock）から取ったものだけを使う（入力のチェックで CarbonImmutable::now() を使わない）
    //   どちらで断るときも 200 の closed（端末は送り直さず、「記録されなかった受付」の一覧に残す）
    //   受け付けないときの2つ目は、決め直す前の時刻（使わない）
    /** @return array{0: JsonResponse|null, 1: OccurredAt} */
    private function gate(Subject $subject, LessonSlot $slot, ?string $capturedAt, CarbonImmutable $receivedAt): array
    {
        $occurred = $this->checkinTime->resolve($capturedAt, $receivedAt);

        $within = $occurred->within(static fn (CarbonImmutable $at): bool => $slot->window->isOpenAt($at));
        if ($within === null) {
            return [$this->closed($slot, $receivedAt), $occurred];
        }

        if (! in_array($slot->period, $this->subjectLessons->periodsOn($subject, $within->at->startOfDay()), true)) {
            return [$this->noLesson($slot), $occurred];
        }

        return [null, $within];
    }

    // その日のその時限に、この授業がないときの返事
    //   受付の画面を開いたあとで授業変更・休校が入った、端末にためておいた受付が届く前に時間割が変わった、など
    //   返事は closed（受付時間の外と同じ扱い。端末は送り直さない）。文で、授業がないことを伝える
    private function noLesson(LessonSlot $slot): JsonResponse
    {
        return CheckinResource::reply(CheckinReply::of(
            CheckinResult::Closed,
            "今日の{$slot->period}限に、この授業はありません（休校・授業変更など）。出席は記録できません。",
        ));
    }

    // 受付時間の外のときの返事（端末の時刻でも、サーバーに届いた時刻でも外だった）
    private function closed(LessonSlot $slot, CarbonImmutable $receivedAt): JsonResponse
    {
        $message = $slot->window->hasOpened($receivedAt)
            ? "{$slot->period}限の受付は終わりました（{$slot->window->closesAt->format('G:i')}まで）。出席一覧から手動で登録してください。"
            : "{$slot->period}限の受付は {$slot->window->opensAt->format('G:i')} からです。";

        return CheckinResource::reply(CheckinReply::of(CheckinResult::Closed, $message));
    }

    // この生徒が、この授業のこの時限を受けないときは、その返事（受けるなら null）
    //   日付は、ほかの判定と同じ $occurred->at（判定に使う時刻を1つにそろえる）
    //   返事には、生徒の名前・クラスも、受けない理由（受講者でない・授業変更）も入れない（どの受付の方法でも同じ文。カメラの受付と同じ）
    //     入校証だけなら、拾った入校証をかざすだけで、持ち主の名前やクラスの予定がわかってしまう
    //     顔認証だけなら、照合が別人を選んだときに、その人の名前がわかってしまう
    //     （入校証＋顔認証で顔が一致しないときは、MatchFace が mismatch を返すので、ここには来ない）
    private function notEnrolled(Subject $subject, Student $student, int $period, OccurredAt $occurred): ?CheckinReply
    {
        $hint = 'この時限のこの授業の受講者ではありません';
        $reply = CheckinReply::of(CheckinResult::NotEnrolled, "{$hint}。")->with(['hint' => $hint]);

        // この授業の受講者ではない
        if (! $subject->students()->whereKey($student->id)->exists()) {
            return $reply;
        }

        // その日に休学中・退学済み（受講者でないときと同じ返事にする）
        if (StudentLeave::isAway($student->id, $occurred->at)) {
            return $reply;
        }

        // 受講者だが、クラスの授業変更で、この時限はこの授業を受けないクラスの生徒
        // （生徒のクラスは、この授業の年度の在籍で決まる。クラスが未定の生徒は止めない）
        $date = $occurred->at->startOfDay();
        $classIds = $this->subjectLessons->classIdsOn($subject, $date, $period);
        $classId = $student->enrollmentFor($subject->academicYear)?->school_class_id;
        if ($this->subjectLessons->periodsOn($subject, $date) !== [] && $classIds !== [] && $classId !== null && ! in_array($classId, $classIds, true)) {
            return $reply;
        }

        return null;
    }
}