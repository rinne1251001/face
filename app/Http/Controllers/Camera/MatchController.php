<?php

declare(strict_types=1);

namespace App\Http\Controllers\Camera;

use App\Actions\Checkin\FaceMatchStatus;
use App\Actions\Checkin\MatchFace;
use App\Actions\Checkin\RecordAttendance;
use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Enums\CheckinMode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Camera\CameraCheckinRequest;
use App\Http\Resources\CheckinResource;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\CardRead;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Services\CameraUnlock;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinOutcome;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinResult;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\ClassroomLessonCache;
use App\Services\Checkin\LessonSlot;
use App\Services\Checkin\OccurredAt;
use App\Services\CheckinWindow;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceLookalikes;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

// 教室に置いたカメラの出席受付（記録するのは今日の日付だけ）
//   流れは先生の受付（Teacher\CheckinController）と同じ：入校証をかざす（card）→ 顔認証（store）
//   先生の受付と違うところ
//     ・どの授業の出席を取るかは、時刻と教室で自動で決まる（ClassroomLessons）
//       受付時間が重なるとき（例：9:30〜9:50 は1限の遅刻と2限の出席）は、生徒が受けている授業をまとめて記録する
//     ・受付の一時停止・受付の方法の切り替えは、パスワードを入れないとできない（mode）
//       今の状態はカメラの行（cameras.checkin_mode・paused_at）に入れておき、サーバーでも確かめる（画面を書き換えて送られても受け付けない）
//       セッションには入れない（セッションはリクエストの最後にまるごと書き戻されるので、同時に動いていたリクエストが
//       切り替える前の状態で上書きしてしまう）。変えるときは Camera::updateCheckinState() で、その列だけを UPDATE する
//   出席・遅刻の判定に使う時刻は、1回の受付で1つだけ（CheckinTime が決める $occurred->at）
//     端末から captured_at（かざした・写した時刻）が届き、到着時刻との差が許容範囲なら、その時刻を使う
//     回線が切れていて、あとから届いた送信も、同じ日の受付時間の中なら記録する（先生の確認が必要の印を付ける）
//     closed を返すのは、端末の時刻でもサーバーに届いた時刻でも受付時間の外のときだけ（OccurredAt::within()）
//   なりすまし対策・使い捨ての値・照合・使い回しの検知・照合ログは、先生の受付と共通の MatchFace（App\Actions\Checkin）
//     照合の相手は「この教室で受付中の授業を、この教室で受ける生徒」と、そのそっくりさん（FaceLookalikes）だけ。全校では探さない
//   返事は、先生の受付と同じ形（App\Http\Resources\CheckinResource）
//   受付のたびに読むのは、教室の授業のキャッシュ（ClassroomLessonCache）と、受講者を調べる SQL 1回だけ
//   （生徒の今日の授業を全部読み直すことはしない。クラス未定の生徒の教室も、キャッシュに入れてある）
//   request_id は必須（再送を見分けるキー。サーバーで作ると、送り直しのたびに別の受付になってしまう）
//   記録した出席・タッチの記録には、このカメラ（camera_id）も残す（監査のため）
class MatchController extends Controller
{
    // バリデーションで出すメッセージ
    private const MESSAGES = [
        'idm.required' => '入校証を読み取れませんでした。もう一度かざしてください。',
        'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
        'captured_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
        'request_id.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
        'request_id.uuid' => '受付のキーが正しくありません。ページを再読み込みしてください。',
    ];

    public function __construct(
        private CheckinTime $checkinTime,
        private ClassroomLessonCache $roomLessons, // 教室ごとの「その日の授業」のキャッシュ
        private FaceIndex $faceIndex,
        private FaceLookalikes $lookalikes,        // 顔が似ている生徒どうしの紐づけ（照合の候補に足す）
        private int $queuedAfterSeconds,           // これより遅れて届いた受付は「端末にためておいた受付」（config/school.php の checkin.queued_after_seconds）
        private int $warmAheadSeconds,             // この秒数のうちに受付が始まる授業の照合の候補も、先に用意しておく（config/face.php の index.warm_ahead_seconds）
    ) {}

    // 受付の画面（返事を返したあとで、照合の準備をする。prepareFaces()）
    public function index(Request $request, ChallengeIssuer $issuer): View
    {
        $now = $this->checkinTime->now();
        $camera = $this->camera($request);
        defer(fn () => $this->prepareFaces($camera, $now));

        return view('camera.match', [
            'camera' => $camera,
            'header' => $this->header($camera, $now),
            'state' => $camera->checkinState(),
            'challengePool' => $issuer->poolSize(), // 使い捨ての値を、端末に何個までためておくか
        ]);
    }

    // 画面の上の「いまの授業」（画面が定期的に読み込んで、授業を自動で切り替える）
    // server_time_ms … サーバーの現在時刻（UNIX時刻のミリ秒）。端末が自分の時計とのずれを知るために使う
    // 返事を返したあとで、照合の準備をする（prepareFaces()。カメラは待たない）
    public function lessons(Request $request): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $camera = $this->camera($request);
        defer(fn () => $this->prepareFaces($camera, $receivedAt));

        return response()->json(
            $this->header($camera, $receivedAt)
            + $camera->checkinState()
            + [
                'server_time_ms' => $receivedAt->getTimestampMs(),
                'asset_version' => Vite::manifestHash(), // 画面のファイル（JS・CSS）の版。デプロイで変わる
            ],
        );
    }

    // 顔認証で使う使い捨ての値と、求める動作をまとめて発行する（端末は回線が切れても使えるよう、先にもらっておく）
    public function challenges(Request $request, ChallengeIssuer $issuer): JsonResponse
    {
        return response()->json([
            'enabled' => $issuer->enabled(),
            'challenges' => $issuer->issue(['camera_id' => $this->camera($request)->id], $this->checkinTime->now()),
        ]);
    }

    // 受付の一時停止・再開と、受付の方法の切り替え（パスワードがいる）
    //   カメラの行の、その列だけを書き換える（同時に動いているほかのリクエストに上書きされない。Camera::updateCheckinState()）
    public function mode(Request $request, CameraUnlock $unlock): JsonResponse
    {
        $request->validate(['action' => ['required', Rule::in(['pause', 'resume', ...CheckinMode::values()])]]);
        $camera = $this->camera($request);
        $unlock->check($request, $camera);

        // [受付の方法, 一時停止するか]（null は変えない）
        $action = $request->string('action')->toString();
        [$mode, $paused] = match ($action) {
            'pause' => [null, true],
            'resume' => [null, false],
            default => [CheckinMode::from($action), null],
        };
        $camera->updateCheckinState($mode, $paused);

        return response()->json($camera->checkinState());
    }

    // 入校証がかざされたとき：持ち主を調べて、顔認証に進めるかを返す
    // 入校証のみの受付のときは、顔認証をしないで、ここで出席を記録する
    public function card(Request $request, RecordAttendance $record): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $camera = $this->camera($request);
        $source = ['camera_id' => $camera->id]; // 記録した端末（出席・タッチの記録に残す）
        $validated = $request->validate([
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT], // 入校証をかざした時刻（端末の時計をサーバーに合わせたもの）
            'request_id' => ['required', 'uuid'],   // 再送を見分けるキー（送られてこない古い画面には、再読み込みを求める）
        ], self::MESSAGES);
        $requestId = $request->string('request_id')->toString();

        // 出席・遅刻の判定に使う時刻（この受付の中では、ずっとこの時刻を使う）
        $occurred = $this->checkinTime->resolve(
            $request->filled('captured_at') ? $request->string('captured_at')->toString() : null,
            $receivedAt,
        );

        // 0. 受け付けてよいか（一時停止中・顔認証のみの受付中・この教室の受付時間の外なら、ここで止める）
        $mode = $camera->checkinMode();
        [$stopped, $occurred] = $this->gate($camera, $mode === CheckinMode::Face, $occurred);
        if ($stopped !== null) {
            return $stopped;
        }

        // 1. 登録されている入校証か（先生の受付と同じ）
        $card = StudentCard::with('student.currentEnrollment.schoolClass')
            ->where('idm', StudentCard::normalizeIdm($validated['idm']))
            ->first();
        $student = $card?->student;

        if ($card === null || $student === null) {
            return CheckinResource::reply(CheckinReply::of(
                CheckinResult::UnknownCard,
                '登録されていない入校証です。管理者に登録を依頼してください。',
            ));
        }

        // タッチの記録を残す（だれの入校証が、いつ、どのカメラでかざされたか。同じ request_id の再送では行を増やさない）
        CardRead::recordTouch($card, $student->id, $requestId, $source);

        if (! $card->is_active || ! $student->is_active) {
            return CheckinResource::reply(CheckinReply::of(
                CheckinResult::CardInactive,
                $card->is_active ? "{$student->name} さんは停止中のため、受け付けできません。" : '使用停止中の入校証です。',
            ));
        }

        // 2. この教室の、いまの授業の受講者か（受講者でなければ、顔認証には進まない）
        [$slots, $notEnrolled] = $this->lessonsOf($student, $camera, $occurred->at);
        if ($notEnrolled !== null) {
            return CheckinResource::reply($notEnrolled);
        }

        // 3. 入校証のみの受付なら、ここで記録する（記録の方法は card）
        //    「記録済みか」の確認より先に置く。同じ request_id の再送は RecordAttendance が
        //    「今回の記録」として返すので、送り直しても返事は「記録しました」のまま
        if ($mode === CheckinMode::Card) {
            $outcome = $record->handle($student, $slots, AttendanceMethod::Card, $occurred, $requestId, $source);

            return CheckinResource::reply(CheckinResponse::from($outcome));
        }

        // 4. どの授業も記録済みなら、顔認証はしない
        $recorded = $this->recordedFor($student, $slots, $occurred->at);
        if (count($recorded) === count($slots)) {
            return CheckinResource::reply(CheckinResponse::from(new CheckinOutcome($student, [], $recorded)));
        }

        // 5. 顔認証へ進む
        return CheckinResource::reply(CheckinReply::of(
            CheckinResult::Ready,
            "{$student->name} さんの入校証です。カメラの正面に立ってください。",
            $student,
        ));
    }

    // カメラの画面から特徴量を受け取り、照合して出席を記録する
    // 入校証をかざしたあとの顔認証では、その入校証の IDm も一緒に送られてくる（顔が入校証の持ち主と同じときだけ記録する）
    // 入力のチェックは CameraCheckinRequest がする（IDm は大文字の16進数にそろえてある）
    // なりすまし対策・使い捨ての値・照合・照合ログは、先生の受付と同じ MatchFace がする。ここでは「どの授業を記録するか」だけを決める
    public function store(CameraCheckinRequest $request, MatchFace $matchFace, RecordAttendance $record): JsonResponse
    {
        $receivedAt = $this->checkinTime->now(); // このリクエストの「今」は1回だけ取る
        $occurred = $this->checkinTime->resolve($request->capturedAt(), $receivedAt);
        $camera = $this->camera($request);
        $source = ['camera_id' => $camera->id]; // だれの受付か（照合ログ・出席の記録に残す）

        // 0. 受け付けてよいか（照合する前に止める。照合ログを残さないため）
        //    入校証あり → 入校証＋顔認証の受付中だけ ／ 入校証なし → 顔認証のみの受付中だけ
        $expected = $request->filled('idm') ? CheckinMode::CardFace : CheckinMode::Face;
        [$stopped, $occurred] = $this->gate($camera, $camera->checkinMode() !== $expected, $occurred);
        if ($stopped !== null) {
            return $stopped;
        }

        // 入校証の持ち主（入校証を使わない受付のときは null のまま）。先生の受付と同じ
        $cardStudent = null;
        if ($request->filled('idm')) {
            $cardStudent = StudentCard::usable()
                ->where('idm', $request->string('idm')->toString())
                ->first()
                ?->student;
            if ($cardStudent === null || ! $cardStudent->is_active) {
                return CheckinResource::reply(CheckinReply::of(
                    CheckinResult::UnknownCard,
                    '登録されていない（または使えない）入校証です。もう一度かざしてください。',
                ));
            }
        }

        // 1. この教室で受付中の授業を、この教室で受ける生徒（SQL 1回）
        //    入校証の持ち主が入っていなければ、照合せずに断る（card で確かめ済みなので、ふつうは来ない）
        $attendees = $this->attendees($camera, $occurred->at);
        if ($cardStudent !== null && ! isset($attendees['students'][$cardStudent->id])) {
            return CheckinResource::reply($this->notEnrolledReply());
        }

        // 2. 使い捨ての値 → なりすまし対策 → 照合 → 使い回しの検知 → 照合ログ（MatchFace）
        //    候補は、受講者と、そのそっくりさん（受講者でないそっくりさんを、受講者のだれかとして記録しないため）
        //    入校証あり … 持ち主の写真と、ほかの候補の写真を比べる（verify）
        //    入校証なし … 候補の中だけで照合する（identifyAmong）。候補にいなければ「一致しない」（全校では探さない）
        //    なりすましで断ったときも、だれの入校証で試されたかを残すため、照合ログは書く
        $candidates = $this->lookalikes->withLookalikes(array_keys($attendees['students']));
        $match = $matchFace->handle(
            $request->faceSubmission(),
            $cardStudent,
            $cardStudent !== null ? array_values(array_diff($candidates, [$cardStudent->id])) : $candidates,
            $source, // カメラの受付（先生の受付なら teacher_id が入る）
            $occurred,
        );
        // なりすまし・使い回し・入校証の持ち主と不一致（別の生徒の名前は出さない）・候補のだれとも不一致
        if ($match->status !== FaceMatchStatus::Matched || $match->student === null) {
            return CheckinResource::reply(CheckinResponse::rejected($match, $cardStudent));
        }
        $student = $match->student;

        // 3. 一致したのが、受講者ではない「そっくりさん」だった（名前は出さない）
        $slots = $this->slotsFor($attendees, $student->id, $camera, $occurred->at);
        if ($slots === []) {
            return CheckinResource::reply($this->notEnrolledReply());
        }

        // 4. 出席か遅刻を記録する（入校証をかざしてから顔認証をしたら card_face、顔認証だけなら face）
        $outcome = $record->handle(
            $student,
            $slots,
            $cardStudent !== null ? AttendanceMethod::CardFace : AttendanceMethod::Face,
            $occurred,
            $request->requestId(),
            $source,
            $match->log?->id,
        );

        return CheckinResource::reply(CheckinResponse::from($outcome));
    }

    // 照合の準備（lessons() の返事を返したあと。画面が授業の一覧を読み直すたび＝最大60秒ごと）
    //   1. 写真が変わっていれば、そっくりさんの紐づけを計算し直す（変わった生徒の分だけ。全員分が必要なときは、
    //      ここでは計算せずにジョブ・コマンドにまわす。FaceLookalikes::refreshIfStale(allowFullRebuild: false)）
    //   2. いま受付中の授業と、warmAheadSeconds 秒のうちに受付が始まる授業の候補（受講者とそのそっくりさん）の
    //      特徴量を、メモリ（APCu）に置いておく。最初に受付する生徒も、写真の読み込み・復号を待たない
    //   失敗しても受付は止めない（記録して、次の読み直しでやり直す）
    private function prepareFaces(Camera $camera, CarbonImmutable $now): void
    {
        try {
            $this->lookalikes->refreshIfStale(allowFullRebuild: false);

            $warmed = [];
            foreach ([$now, $now->addSeconds($this->warmAheadSeconds)] as $at) {
                if (! $at->isSameDay($now)) {
                    continue;
                }
                $roster = array_keys($this->attendees($camera, $at)['students']);
                if ($roster === []) {
                    continue;
                }
                $candidates = $this->lookalikes->withLookalikes($roster);
                $key = implode(',', $candidates);
                if (! isset($warmed[$key])) {
                    $warmed[$key] = true;
                    $this->faceIndex->warmCandidates($candidates);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    // この教室で $at に受付時間の授業（ClassroomLessonCache）と、それをこの教室で受ける生徒
    //   受講しているか・その授業の年度のクラスを、SQL 1回で調べる
    //   そのクラスがこの教室でその時限を受けるクラスなら、この教室の受講者（クラス未定の生徒は unassigned_here で決める）
    //   その日に休学中・退学済みの生徒は入れない（入校証をかざしても「受講者ではありません」になる）
    //   ClassroomLessonCache::attendsHere()
    //   $studentId を渡すと、その生徒の分だけを調べる（入校証がかざされたとき）
    /**
     * @return array{lessons: list<array{subject_id: int, subject_name: string, period: int, room_class_ids: list<int|null>, unassigned_here: bool}>, students: array<int, list<int>>}
     *         students … 生徒ID => この教室で受ける授業（lessons の添字）
     */
    private function attendees(Camera $camera, CarbonImmutable $at, ?int $studentId = null): array
    {
        $today = $at->startOfDay();
        $open = array_values(array_filter(
            $this->roomLessons->forClassroom($camera->classroom_id, $today),
            static fn (array $lesson): bool => CheckinWindow::for($today, $lesson['period'])->isOpenAt($at),
        ));
        if ($open === []) {
            return ['lessons' => [], 'students' => []];
        }

        // 授業ID => lessons の添字（同じ授業の2つの時限が、同時に受付中のこともある。例：連続した授業の遅刻と出席）
        $bySubject = [];
        foreach ($open as $i => $lesson) {
            $bySubject[$lesson['subject_id']][] = $i;
        }

        // 受講生と、その授業の年度のクラス（クラス未定なら null）。その日に休学中・退学済みの生徒は入れない（StudentLeave）
        $day = $today->toDateString();
        $query = DB::table('student_subject')
            ->join('subjects', 'subjects.id', '=', 'student_subject.subject_id')
            ->leftJoin('enrollments', static fn (JoinClause $join): JoinClause => $join
                ->on('enrollments.student_id', '=', 'student_subject.student_id')
                ->on('enrollments.academic_year_id', '=', 'subjects.academic_year_id'))
            ->whereIn('student_subject.subject_id', array_keys($bySubject))
            ->whereNotExists(static fn (QueryBuilder $leave): QueryBuilder => StudentLeave::whereCovers(
                $leave->selectRaw('1')->from('student_leaves')->whereColumn('student_leaves.student_id', 'student_subject.student_id'),
                $day,
            ))
            ->select(['student_subject.student_id', 'student_subject.subject_id', 'enrollments.school_class_id']);
        if ($studentId !== null) {
            $query->where('student_subject.student_id', $studentId);
        }

        $students = [];
        foreach ($query->get() as $row) {
            $classId = $row->school_class_id === null ? null : (int) $row->school_class_id;
            foreach ($bySubject[(int) $row->subject_id] ?? [] as $i) {
                if (ClassroomLessonCache::attendsHere($open[$i], $classId)) {
                    $students[(int) $row->student_id][] = $i;
                }
            }
        }

        return ['lessons' => $open, 'students' => $students];
    }

    // attendees() のうち、この生徒がこの教室で受ける授業（受けないなら空）
    /**
     * @param  array{lessons: list<array{subject_id: int, subject_name: string, period: int, room_class_ids: list<int|null>, unassigned_here: bool}>, students: array<int, list<int>>}  $attendees
     * @return list<LessonSlot>
     */
    private function slotsFor(array $attendees, int $studentId, Camera $camera, CarbonImmutable $at): array
    {
        $mine = array_map(
            static fn (int $i): array => $attendees['lessons'][$i],
            array_values(array_unique($attendees['students'][$studentId] ?? [])),
        );
        if ($mine === []) {
            return [];
        }

        $today = $at->startOfDay();
        $subjects = Subject::query()->whereKey(array_column($mine, 'subject_id'))->get()->keyBy('id');
        $slots = [];
        foreach ($mine as $lesson) {
            $subject = $subjects->get($lesson['subject_id']);
            if ($subject !== null) { // キャッシュを作ったあとに削除された授業は飛ばす
                $slots[] = new LessonSlot(
                    $subject,
                    $lesson['period'],
                    CheckinWindow::for($today, $lesson['period']),
                    [$camera->classroom_id],
                    $lesson['room_class_ids'],
                    $lesson['unassigned_here'],
                );
            }
        }

        return $slots;
    }

    // ログイン中のカメラ（教室も読み込む）
    private function camera(Request $request): Camera
    {
        /** @var Camera $camera */
        $camera = $request->user('camera');

        return $camera->loadMissing('classroom');
    }

    // 受け付けてよいか。受け付けないときは返事、受け付けるときは判定に使う時刻（決め直したもの）
    //   $wrongMode … 画面の受付の方法が、カメラの行の受付の方法と違う（別のタブ・別の端末で切り替えた、など）
    //   端末の時刻で受付時間の外でも、サーバーに届いた時刻で中なら、届いた時刻で受け付ける（OccurredAt::within()）
    //   端末にためておいた受付（回線が切れていた間の分）は、かざした・写した時点では受付中だったので、
    //   あとから一時停止していても断らない（授業の終わりに一時停止したあとで、まとめて届くことがある）
    //   受付の方法の違いは、ためておいた受付でも断る（入校証のみへのすり替えを防ぐ）。端末は「記録されなかった受付」に残す
    //   受付の状態（一時停止・受付の方法）は、このリクエストでログインの確認のときに読んだカメラの行の値（Camera::checkinState()）
    /** @return array{0: JsonResponse|null, 1: OccurredAt} */
    private function gate(Camera $camera, bool $wrongMode, OccurredAt $occurred): array
    {
        if (! $occurred->wasQueued($this->queuedAfterSeconds) && $camera->isPaused()) {
            return [CheckinResource::reply(CheckinReply::of(CheckinResult::Paused, '受付を一時停止しています。')), $occurred];
        }
        if ($wrongMode) {
            return [CheckinResource::reply(CheckinReply::of(CheckinResult::ModeChanged, '受付の方法が変わりました。もう一度お願いします。')), $occurred];
        }

        $within = $occurred->within(fn (CarbonImmutable $at): bool => $this->header($camera, $at)['open']);
        if ($within === null) {
            $header = $this->header($camera, $occurred->receivedAt);

            return [CheckinResource::reply(CheckinReply::of(CheckinResult::Closed, "受付時間外です。{$header['lessons'][0]['sub']}")), $occurred];
        }

        return [null, $within];
    }

    // 画面の上に出す「いまの授業」
    //   open       … この教室で、いま受付時間の授業があるか
    //   lessons    … 画面の上に出す行（title が大きい文字、sub が小さい文字）
    //   refresh_in … 次に表示が変わる（受付が始まる・遅刻になる・受付が終わる）までの秒数（最大60秒）
    // 授業の一覧は ClassroomLessonCache から読む（ClassroomLessons::in() は年度の全授業と受講生を読むので、
    // ポーリングや受付のたびには呼ばない。キャッシュは時間割を変えるとすぐ、それ以外の変更は設定の秒数で作り直される）
    /** @return array{open: bool, lessons: list<array{title: string, sub: string}>, refresh_in: int} */
    private function header(Camera $camera, CarbonInterface $now): array
    {
        $today = CarbonImmutable::instance($now)->startOfDay();
        // キャッシュには授業ID・授業名・時限だけが入っているので、受付時間（window）はここで付ける
        $lessons = array_map(
            fn (array $lesson) => $lesson + ['window' => CheckinWindow::for($today, $lesson['period'])],
            $this->roomLessons->forClassroom($camera->classroom_id, $today),
        );
        $day = Subject::DAYS[$today->dayOfWeekIso].'曜';

        $open = array_values(array_filter($lessons, fn (array $lesson) => $lesson['window']->isOpenAt($now)));
        if ($open !== []) {
            $items = array_map(fn (array $lesson) => [
                'title' => $lesson['subject_name'],
                'sub' => "{$day}{$lesson['period']}限（{$this->windowLabel($lesson['window'], $now)}）",
            ], $open);
        } else {
            // 受付時間の外：次の授業を出す
            $next = collect($lessons)->first(fn (array $lesson) => $lesson['window']->opensAt->gt($now));
            $items = [[
                'title' => '受付時間外',
                'sub' => match (true) {
                    $next !== null => "次の授業は {$next['period']}限 {$next['subject_name']}（{$next['window']->opensAt->format('G:i')}から受付）",
                    $lessons === [] => '今日は、この教室の授業はありません',
                    default => '今日の授業は終わりました',
                },
            ]];
        }

        // 次に表示が変わる時刻（受付の開始・遅刻になる分・受付の終了の次の分）までの秒数
        $changes = collect($lessons)
            ->flatMap(fn (array $lesson) => [
                $lesson['window']->opensAt,
                $lesson['window']->startsAt->copy()->addMinute(),
                $lesson['window']->closesAt->copy()->addMinute(),
            ])
            ->filter(fn (CarbonInterface $time) => $time->gt($now));
        $refreshIn = $changes->isEmpty() ? 60 : (int) ceil($now->diffInSeconds($changes->min()));

        return ['open' => $open !== [], 'lessons' => $items, 'refresh_in' => max(1, min(60, $refreshIn))];
    }

    // 受付時間の表示：出席になる間は「8:30~9:00」、遅刻になる間は「遅刻 9:01~9:50」
    private function windowLabel(CheckinWindow $window, CarbonInterface $now): string
    {
        return $window->statusAt($now) === AttendanceStatus::Late
            ? '遅刻 '.$window->startsAt->copy()->addMinute()->format('G:i').'~'.$window->closesAt->format('G:i')
            : $window->opensAt->format('G:i').'~'.$window->startsAt->format('G:i');
    }

    // この教室の、$at の時点で受付時間の授業のうち、この生徒がこの教室で受けるもの
    // 1つもなければ、2つ目にその返事（not_enrolled）を返す
    //   教室の授業のキャッシュと、SQL 1回で決める（attendees()。クラス未定の生徒も同じ）
    /** @return array{0: list<LessonSlot>, 1: CheckinReply|null} */
    private function lessonsOf(Student $student, Camera $camera, CarbonImmutable $at): array
    {
        $slots = $this->slotsFor($this->attendees($camera, $at, $student->id), $student->id, $camera, $at);

        return $slots !== [] ? [$slots, null] : [[], $this->notEnrolledReply()];
    }

    // 受講者でないときの返事には、生徒の名前・クラスも、ほかの教室の名前も入れない（どの受付の方法でも同じ文）
    //   入校証だけなら、拾った入校証をかざすだけで、持ち主の名前やいまいる教室がわかってしまう
    //   顔認証だけなら、照合が受講者でないそっくりさんを選んだときに、その人の名前がわかってしまう
    //   （入校証＋顔認証で顔が一致しないときは、MatchFace が mismatch を返すので、ここには来ない）
    //   message … 状態の行に出す文
    //   hint    … カメラの上の案内と、顔の枠に出す文
    private function notEnrolledReply(): CheckinReply
    {
        $hint = 'この教室の今の授業の受講者ではありません';

        return CheckinReply::of(CheckinResult::NotEnrolled, "{$hint}。")->with(['hint' => $hint]);
    }

    // 記録済みの出席（授業と、その出席記録の組）
    /**
     * @param  list<LessonSlot>  $slots
     * @return list<array{slot: LessonSlot, attendance: Attendance}>
     */
    private function recordedFor(Student $student, array $slots, CarbonImmutable $at): array
    {
        $recorded = [];
        foreach ($slots as $slot) {
            $attendance = Attendance::query()
                ->where('student_id', $student->id)
                ->where('subject_id', $slot->subject->id)
                ->where('date', $at->toDateString())
                ->where('period', $slot->period)
                ->first();
            if ($attendance !== null) {
                $recorded[] = ['slot' => $slot, 'attendance' => $attendance];
            }
        }

        return $recorded;
    }
}