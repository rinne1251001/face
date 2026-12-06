<?php

declare(strict_types=1);

namespace App\Http\Controllers\Camera;

use App\Actions\Checkin\RecordAttendance;
use App\Enums\AttendanceMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Camera\CameraCheckinRequest;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\Classroom;
use App\Models\MatchLog;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Services\CameraUnlock;
use App\Services\Checkin\CheckinOutcome;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\ClassroomLessonCache;
use App\Services\Checkin\LessonSlot;
use App\Services\CheckinWindow;
use App\Services\ClassroomLessons;
use App\Services\Face\FaceIndex;
use App\Services\Face\LivenessCheck;
use App\Services\FaceMatcher;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 教室に置いたカメラの出席受付（記録するのは今日の日付だけ）
//   流れは先生の受付（Teacher\CheckinController）と同じ：入校証をかざす（card）→ 顔認証（store）
//   先生の受付と違うところ
//     ・どの授業の出席を取るかは、時刻と教室で自動で決まる（ClassroomLessons）
//       受付時間が重なるとき（例：9:30〜9:50 は1限の遅刻と2限の出席）は、生徒が受けている授業をまとめて記録する
//     ・受付の一時停止・受付の方法の切り替えは、パスワードを入れないとできない（mode）
//       今の状態はセッションに入れておき、サーバーでも確かめる（画面を書き換えて送られても受け付けない）
//   出席・遅刻の判定に使う時刻は、1回の受付で1つだけ（CheckinTime が決める $occurred->at）
//     端末から captured_at（かざした・写した時刻）が届き、到着時刻との差が許容範囲なら、その時刻を使う
class MatchController extends Controller
{
    // 受付の方法（face-checkin.js と同じ）
    private const MODES = ['card_face', 'face', 'card'];

    // バリデーションで出すメッセージ
    private const MESSAGES = [
        'idm.required' => '入校証を読み取れませんでした。もう一度かざしてください。',
        'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
        'captured_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
    ];

    public function __construct(
        private ClassroomLessons $lessons,
        private CheckinTime $checkinTime,
        private ClassroomLessonCache $roomLessons, // 教室ごとの「その日の授業」のキャッシュ（header() で使う）
    ) {}

    // 受付の画面
    public function index(Request $request): View
    {
        $camera = $this->camera($request);

        return view('camera.match', [
            'camera' => $camera,
            'header' => $this->header($camera, now()),
            'state' => $this->state($request),
        ]);
    }

    // 画面の上の「いまの授業」（画面が定期的に読み込んで、授業を自動で切り替える）
    // server_time_ms … サーバーの現在時刻（UNIX時刻のミリ秒）。端末が自分の時計とのずれを知るために使う
    public function lessons(Request $request): JsonResponse
    {
        $receivedAt = CarbonImmutable::now(); // このリクエストの「今」は1回だけ取る

        return response()->json(
            $this->header($this->camera($request), $receivedAt)
            + $this->state($request)
            + [
                'server_time_ms' => $receivedAt->getTimestampMs(),
                'asset_version' => Vite::manifestHash(), // 画面のファイル（JS・CSS）の版。デプロイで変わる
            ],
        );
    }

    // 受付の一時停止・再開と、受付の方法の切り替え（パスワードがいる）
    public function mode(Request $request, CameraUnlock $unlock): JsonResponse
    {
        $request->validate(['action' => ['required', Rule::in(['pause', 'resume', ...self::MODES])]]);
        $unlock->check($request, $this->camera($request));

        $action = $request->string('action')->toString();
        match ($action) {
            'pause' => $request->session()->put('camera_checkin.paused', true),
            'resume' => $request->session()->put('camera_checkin.paused', false),
            default => $request->session()->put('camera_checkin.mode', $action),
        };

        return response()->json($this->state($request));
    }

    // 入校証がかざされたとき：持ち主を調べて、顔認証に進めるかを返す
    // 入校証のみの受付のときは、顔認証をしないで、ここで出席を記録する
    public function card(Request $request, RecordAttendance $record): JsonResponse
    {
        $receivedAt = CarbonImmutable::now(); // このリクエストの「今」は1回だけ取る
        $camera = $this->camera($request);
        $validated = $request->validate([
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT], // 入校証をかざした時刻（端末の時計をサーバーに合わせたもの）
            'request_id' => ['nullable', 'uuid'],   // 再送を見分けるキー（送られてこなければサーバーで作る）
        ], self::MESSAGES);

        // 出席・遅刻の判定に使う時刻（この受付の中では、ずっとこの時刻を使う）
        $occurred = $this->checkinTime->resolve(
            $request->filled('captured_at') ? $request->string('captured_at')->toString() : null,
            $receivedAt,
        );

        // 0. 受け付けてよいか（一時停止中・顔認証のみの受付中・この教室の受付時間の外なら、ここで止める）
        $mode = $this->state($request)['mode'];
        $stopped = $this->stopped($request, $camera, $mode === 'face', $occurred->at);
        if ($stopped !== null) {
            return $stopped;
        }

        // 1. 登録されている入校証か（先生の受付と同じ）
        $card = StudentCard::with('student.currentEnrollment.schoolClass')
            ->where('idm', StudentCard::normalizeIdm($validated['idm']))
            ->first();
        $student = $card?->student;

        if ($card === null || $student === null) {
            return response()->json([
                'result' => 'unknown_card',
                'message' => '登録されていない入校証です。管理者に登録を依頼してください。',
            ]);
        }

        // タッチの記録を残す（だれの入校証が、いつかざされたか）
        $card->reads()->create(['student_id' => $student->id]);

        if (! $card->is_active || ! $student->is_active) {
            return response()->json([
                'result' => 'card_inactive',
                'message' => $card->is_active ? "{$student->name} さんは停止中のため、受け付けできません。" : '使用停止中の入校証です。',
            ]);
        }

        // 2. この教室の、いまの授業の受講者か
        [$slots, $notEnrolled] = $this->lessonsOf($student, $camera, $occurred->at, showRoom: false);
        if ($notEnrolled !== null) {
            return response()->json(['result' => 'not_enrolled', 'student' => CheckinResponse::student($student)] + $notEnrolled);
        }

        // 3. 入校証のみの受付なら、ここで記録する（記録の方法は card）
        //    「記録済みか」の確認より先に置く。同じ request_id の再送は RecordAttendance が
        //    「今回の記録」として返すので、送り直しても返事は「記録しました」のまま
        if ($mode === 'card') {
            $requestId = $request->filled('request_id') ? $request->string('request_id')->toString() : (string) Str::uuid();
            $outcome = $record->handle($student, $slots, AttendanceMethod::Card, $occurred, $requestId);

            return response()->json(CheckinResponse::from($outcome));
        }

        // 4. どの授業も記録済みなら、顔認証はしない
        $recorded = $this->recordedFor($student, $slots, $occurred->at);
        if (count($recorded) === count($slots)) {
            return response()->json(CheckinResponse::from(new CheckinOutcome($student, [], $recorded)));
        }

        // 5. 顔認証へ進む
        return response()->json([
            'result' => 'ready',
            'student' => CheckinResponse::student($student),
            'message' => "{$student->name} さんの入校証です。カメラの正面に立ってください。",
        ]);
    }

    // カメラの画面から特徴量を受け取り、照合して出席を記録する
    // 入校証をかざしたあとの顔認証では、その入校証の IDm も一緒に送られてくる（顔が入校証の持ち主と同じときだけ記録する）
    // 入力のチェックは CameraCheckinRequest がする（IDm は大文字の16進数にそろえてある）
    public function store(CameraCheckinRequest $request, FaceIndex $faceIndex, LivenessCheck $liveness, RecordAttendance $record): JsonResponse
    {
        $receivedAt = CarbonImmutable::now(); // このリクエストの「今」は1回だけ取る
        $occurred = $this->checkinTime->resolve($request->capturedAt(), $receivedAt);
        $camera = $this->camera($request);

        // 0. 受け付けてよいか（照合する前に止める。照合ログを残さないため）
        //    入校証あり → 入校証＋顔認証の受付中だけ ／ 入校証なし → 顔認証のみの受付中だけ
        $mode = $this->state($request)['mode'];
        $stopped = $this->stopped($request, $camera, $mode !== ($request->filled('idm') ? 'card_face' : 'face'), $occurred->at);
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
                return response()->json([
                    'result' => 'unknown_card',
                    'message' => '登録されていない（または使えない）入校証です。もう一度かざしてください。',
                ]);
            }
        }

        // なりすまし対策：写真・スマホの画面・録画ではないか（ブラウザの判定を、サーバーの基準でも確かめる）
        //   照合はしないが、だれの入校証で試されたかを残すため、照合ログは書く
        $modelVersion = $request->string('model_version')->toString();
        $scores = ['real_score' => $request->float('real'), 'live_score' => $request->float('live')];
        if (! $liveness->passes($scores['real_score'], $scores['live_score'])) {
            MatchLog::query()->createOrFirst(
                ['request_id' => $request->requestId()],
                ['student_id' => $cardStudent?->id, 'accepted' => false, 'spoof' => true,  'model_version' => $modelVersion, 'camera_id' => $camera->id] + $scores,
            );

            return response()->json([
                'result' => 'spoof',
                'student' => $cardStudent !== null ? CheckinResponse::student($cardStudent) : null,
                'message' => '写真や画面ではなく、本人がカメラの前に立ってください。',
            ]);
        }

        // 照合（FaceIndex）
        //   入校証あり … 持ち主の写真と、この教室で受付中の授業の受講者の写真とだけ比べる（verify）
        //   入校証なし … 生徒ごとの平均ベクトルで上位5人に絞ってから、その人たちの写真と比べる（identify）
        //   特徴量の形のチェック（次元数・数値か）は、これまでどおり FaceMatcher::toUnitVector() でする
        $query = FaceMatcher::toUnitVector($request->input('embedding'));
        $result = $cardStudent !== null
            ? $faceIndex->verify($cardStudent, $query, $this->rivalIds($camera, $cardStudent, $occurred->at))
            : $faceIndex->identify($query);

        // 照合ログ（同じ request_id の再送なら、新しいログは作らずに前のログを使う）
        //   入校証ありのときは、student_id が入校証の持ち主、second_student_id がいちばん近かった受講者になる
        $log = MatchLog::query()->createOrFirst(
            ['request_id' => $request->requestId()],
            $result->toLogAttributes() + $scores + [
                'model_version' => $modelVersion,
                'camera_id' => $camera->id, // カメラの受付（先生の受付なら teacher_id が入る）
            ],
        );

        // 一致した生徒（一致しなければ null）
        //   入校証あり … 持ち主本人（verify は持ち主かどうかだけを判定する）
        //   入校証なし … いちばん近かった生徒（クラス名を返すので、在籍とクラスも読み込む）
        $student = match (true) {
            ! $result->accepted => null,
            $cardStudent !== null => $cardStudent,
            default => Student::with('currentEnrollment.schoolClass')->find($result->bestStudentId),
        };

        // 1. 入校証をかざしたとき：顔が、入校証の持ち主と同じ生徒か（別の生徒の名前は出さない）
        if ($cardStudent !== null && $student?->id !== $cardStudent->id) {
            return response()->json([
                'result' => 'mismatch',
                'student' => CheckinResponse::student($cardStudent),
                'message' => "入校証の持ち主（{$cardStudent->name} さん）の顔と一致しませんでした。",
            ]);
        }

        // 1-2. 入校証なしのとき：登録済みの生徒と一致しなかった
        if ($student === null) {
            return response()->json([
                'result' => 'unknown',
                'message' => '登録されている生徒と一致しませんでした。',
            ]);
        }

        // 2. 生徒は特定できたが、この教室の、いまの授業の受講者ではない
        [$slots, $notEnrolled] = $this->lessonsOf($student, $camera, $occurred->at, showRoom: true);
        if ($notEnrolled !== null) {
            return response()->json(['result' => 'not_enrolled', 'student' => CheckinResponse::student($student)] + $notEnrolled);
        }

        // 3. 出席か遅刻を記録する（入校証をかざしてから顔認証をしたら card_face、顔認証だけなら face）
        $outcome = $record->handle(
            $student,
            $slots,
            $cardStudent !== null ? AttendanceMethod::CardFace : AttendanceMethod::Face,
            $occurred,
            $request->requestId(),
            $log->id,
        );

        return response()->json(CheckinResponse::from($outcome));
    }

    // 入校証＋顔認証で、持ち主と比べる相手の生徒ID
    //   この教室で $at に受付中の授業の受講者（持ち主は除く）。他人のほうが顔が近ければ、不一致にするため
    //   授業の一覧は header() と同じキャッシュから読む（ClassroomLessons::in() は呼ばない）
    /** @return list<int> */
    private function rivalIds(Camera $camera, Student $owner, CarbonImmutable $at): array
    {
        $today = $at->startOfDay();
        $subjectIds = [];
        foreach ($this->roomLessons->forClassroom($camera->classroom_id, $today) as $lesson) {
            if (CheckinWindow::for($today, $lesson['period'])->statusAt($at) !== null) {
                $subjectIds[] = $lesson['subject_id'];
            }
        }
        if ($subjectIds === []) {
            return [];
        }

        return array_values(Student::query()
            ->whereHas('subjects', fn ($subjects) => $subjects->whereKey(array_values(array_unique($subjectIds))))
            ->whereKeyNot($owner->id)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all());
    }

    // ログイン中のカメラ（教室も読み込む）
    private function camera(Request $request): Camera
    {
        /** @var Camera $camera */
        $camera = $request->user('camera');

        return $camera->loadMissing('classroom');
    }

    // 受付の状態（セッションに入れておく。ログアウトすると消えて、ふだんの受付に戻る）
    //   mode   … 受付の方法（card_face／face／card）
    //   paused … 一時停止中か
    /** @return array{mode: string, paused: bool} */
    private function state(Request $request): array
    {
        $mode = $request->session()->get('camera_checkin.mode');

        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'card_face',
            'paused' => (bool) $request->session()->get('camera_checkin.paused', false),
        ];
    }

    // 受け付けないときの返事（受け付けてよいなら null）
    //   $wrongMode … 画面の受付の方法が、セッションの受付の方法と違う（別のタブで切り替えた、など）
    //   $at        … 受付時間の内か外かを判定する時刻（その受付の $occurred->at）
    private function stopped(Request $request, Camera $camera, bool $wrongMode, CarbonInterface $at): ?JsonResponse
    {
        if ($this->state($request)['paused']) {
            return response()->json(['result' => 'paused', 'message' => '受付を一時停止しています。']);
        }
        if ($wrongMode) {
            return response()->json(['result' => 'mode_changed', 'message' => '受付の方法が変わりました。もう一度お願いします。']);
        }

        $header = $this->header($camera, $at);
        if (! $header['open']) {
            return response()->json(['result' => 'closed', 'message' => "受付時間外です。{$header['lessons'][0]['sub']}"]);
        }

        return null;
    }

    // 画面の上に出す「いまの授業」
    //   open       … この教室で、いま受付時間の授業があるか
    //   lessons    … 画面の上に出す行（title が大きい文字、sub が小さい文字）
    //   refresh_in … 次に表示が変わる（受付が始まる・遅刻になる・受付が終わる）までの秒数（最大60秒）
    // 授業の一覧は ClassroomLessonCache から読む（ClassroomLessons::in() は年度の全授業と受講生を読むので、
    // ポーリングや受付のたびには呼ばない。キャッシュは時間割を変えるとすぐ、それ以外の変更は60秒で作り直される）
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

        $open = array_values(array_filter($lessons, fn (array $lesson) => $lesson['window']->statusAt($now) !== null));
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
        return $window->statusAt($now) === 'late'
            ? '遅刻 '.$window->startsAt->copy()->addMinute()->format('G:i').'~'.$window->closesAt->format('G:i')
            : $window->opensAt->format('G:i').'~'.$window->startsAt->format('G:i');
    }

    // この教室の、$at の時点で受付時間の授業のうち、この生徒が受けるもの
    // 1つもなければ、2つ目にその理由を返す
    //   message … 状態の行に出す文
    //   hint    … カメラの上の案内と、受付結果の表に出す文（名前は別に出るので、名前を入れない）
    //   $showRoom … ほかの教室の名前を教えてよいか。顔で本人と確かめたあと（store）だけ true にする
    //               入校証だけ（card）で教えると、拾った入校証をかざすだけで、本人がいまどの教室にいるかがわかってしまう
    /** @return array{0: list<LessonSlot>, 1: array{message: string, hint: string}|null} */
    private function lessonsOf(Student $student, Camera $camera, CarbonImmutable $at, bool $showRoom): array
    {
        $open = array_values(array_filter(
            $this->lessons->forStudent($student, $at->startOfDay()),
            fn (array $lesson) => $lesson['window']->statusAt($at) !== null,
        ));
        $here = array_values(array_filter($open, fn (array $lesson) => in_array($camera->classroom_id, $lesson['room_ids'], true)));
        if ($here !== []) {
            // ClassroomLessons はまだ配列を返すので、ここで LessonSlot に詰め替える
            return [array_map(
                fn (array $lesson) => new LessonSlot($lesson['subject'], $lesson['period'], $lesson['window'], $lesson['room_ids']),
                $here,
            ), null];
        }

        // ほかの教室で授業があるなら、その教室を教える（顔で本人と確かめたときだけ）
        $elsewhere = $showRoom ? collect($open)->first(fn (array $lesson) => $lesson['room_ids'] !== []) : null;
        if ($elsewhere !== null) {
            $rooms = Classroom::whereKey($elsewhere['room_ids'])->orderBy('name')->pluck('name')->implode('・');
            $hint = "今の授業（{$elsewhere['period']}限 {$elsewhere['subject']->name}）は、{$rooms}です";

            return [[], ['message' => "{$student->name} さんの{$hint}。", 'hint' => $hint]];
        }

        $hint = 'この教室の今の授業の受講者ではありません';

        return [[], ['message' => "{$student->name} さんは、{$hint}。", 'hint' => $hint]];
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