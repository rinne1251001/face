<?php

namespace App\Http\Controllers\Camera;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\Classroom;
use App\Models\MatchLog;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Services\CameraUnlock;
use App\Services\CheckinWindow;
use App\Services\ClassroomLessons;
use App\Services\FaceMatcher;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 教室に置いたカメラの出席受付（記録するのは今日の日付だけ）
//   流れは先生の受付（Teacher\CheckinController）と同じ：入校証をかざす（card）→ 顔認証（store）
//   先生の受付と違うところ
//     ・どの授業の出席を取るかは、時刻と教室で自動で決まる（ClassroomLessons）
//       受付時間が重なるとき（例：9:30〜9:50 は1限の遅刻と2限の出席）は、生徒が受けている授業をまとめて記録する
//     ・受付の一時停止・受付の方法の切り替えは、パスワードを入れないとできない（mode）
//       今の状態はセッションに入れておき、サーバーでも確かめる（画面を書き換えて送られても受け付けない）
class MatchController extends Controller
{
    // 受付の方法（face-checkin.js と同じ）
    private const MODES = ['card_face', 'face', 'card'];

    // IDm のバリデーションで出すメッセージ
    private const IDM_MESSAGES = [
        'idm.required' => '入校証を読み取れませんでした。もう一度かざしてください。',
        'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
    ];

    public function __construct(private ClassroomLessons $lessons) {}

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
    public function lessons(Request $request): JsonResponse
    {
        return response()->json($this->header($this->camera($request), now()) + $this->state($request));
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
    public function card(Request $request): JsonResponse
    {
        $camera = $this->camera($request);
        $validated = $request->validate([
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
        ], self::IDM_MESSAGES);

        // 0. 受け付けてよいか（一時停止中・顔認証のみの受付中・この教室の受付時間の外なら、ここで止める）
        $mode = $this->state($request)['mode'];
        $stopped = $this->stopped($request, $camera, $mode === 'face');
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
        [$lessons, $notEnrolled] = $this->lessonsOf($student, $camera);
        if ($notEnrolled !== null) {
            return response()->json(['result' => 'not_enrolled', 'student' => FaceMatcher::summary($student)] + $notEnrolled);
        }

        // 3. どの授業も記録済みなら、顔認証はしない
        $recorded = $this->recordedFor($student, $lessons);
        if (count($recorded) === count($lessons)) {
            return $this->result($student, $lessons, [], $recorded);
        }

        // 4. 入校証のみの受付なら、顔認証をしないで、ここで記録する（記録の方法は card）
        if ($mode === 'card') {
            return $this->record($student, $lessons, 'card');
        }

        // 5. 顔認証へ進む
        return response()->json([
            'result' => 'ready',
            'student' => FaceMatcher::summary($student),
            'message' => "{$student->name} さんの入校証です。カメラの正面に立ってください。",
        ]);
    }

    // カメラの画面から特徴量を受け取り、照合して出席を記録する
    // 入校証をかざしたあとの顔認証では、その入校証の IDm も一緒に送られてくる（顔が入校証の持ち主と同じときだけ記録する）
    public function store(Request $request, FaceMatcher $matcher): JsonResponse
    {
        $camera = $this->camera($request);
        $request->validate([
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],
            'idm' => ['nullable', 'string', 'regex:'.StudentCard::IDM_PATTERN],
        ], ['model_version.in' => 'モデルのバージョンがサーバー設定と一致しません。'] + self::IDM_MESSAGES);

        // 0. 受け付けてよいか（照合する前に止める。照合ログを残さないため）
        //    入校証あり → 入校証＋顔認証の受付中だけ ／ 入校証なし → 顔認証のみの受付中だけ
        $mode = $this->state($request)['mode'];
        $stopped = $this->stopped($request, $camera, $mode !== ($request->filled('idm') ? 'card_face' : 'face'));
        if ($stopped !== null) {
            return $stopped;
        }

        // 入校証の持ち主（入校証を使わない受付のときは null のまま）。先生の受付と同じ
        $cardStudent = null;
        if ($request->filled('idm')) {
            $cardStudent = StudentCard::usable()
                ->where('idm', StudentCard::normalizeIdm($request->input('idm')))
                ->first()
                ?->student;
            if ($cardStudent === null || ! $cardStudent->is_active) {
                return response()->json([
                    'result' => 'unknown_card',
                    'message' => '登録されていない（または使えない）入校証です。もう一度かざしてください。',
                ]);
            }
        }

        // 照合は登録済みの全生徒を対象にする（先生の受付と同じ）
        $query = FaceMatcher::toUnitVector($request->input('embedding'));
        $result = $matcher->match($query, $request->input('model_version'));

        $log = MatchLog::create([
            'student_id' => $result['best_student_id'],
            'second_student_id' => $result['second_student_id'],
            'similarity' => $result['similarity'],
            'margin' => $result['margin'],
            'accepted' => $result['accepted'],
            'model_version' => $request->input('model_version'),
            'camera_id' => $camera->id, // カメラの受付（先生の受付なら teacher_id が入る）
        ]);

        $student = $result['accepted'] ? $result['student'] : null;

        // 1. 入校証をかざしたとき：顔が、入校証の持ち主と同じ生徒か（別の生徒の名前は出さない）
        if ($cardStudent !== null && $student?->id !== $cardStudent->id) {
            return response()->json([
                'result' => 'mismatch',
                'student' => FaceMatcher::summary($cardStudent),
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
        [$lessons, $notEnrolled] = $this->lessonsOf($student, $camera);
        if ($notEnrolled !== null) {
            return response()->json(['result' => 'not_enrolled', 'student' => FaceMatcher::summary($student)] + $notEnrolled);
        }

        // 3. 出席か遅刻を記録する（入校証をかざしてから顔認証をしたら card_face、顔認証だけなら face）
        return $this->record($student, $lessons, $cardStudent !== null ? 'card_face' : 'face', $log->id);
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
    private function stopped(Request $request, Camera $camera, bool $wrongMode): ?JsonResponse
    {
        if ($this->state($request)['paused']) {
            return response()->json(['result' => 'paused', 'message' => '受付を一時停止しています。']);
        }
        if ($wrongMode) {
            return response()->json(['result' => 'mode_changed', 'message' => '受付の方法が変わりました。もう一度お願いします。']);
        }

        $header = $this->header($camera, now());
        if (! $header['open']) {
            return response()->json(['result' => 'closed', 'message' => "受付時間外です。{$header['lessons'][0]['sub']}"]);
        }

        return null;
    }

    // 画面の上に出す「いまの授業」
    //   open       … この教室で、いま受付時間の授業があるか
    //   lessons    … 画面の上に出す行（title が大きい文字、sub が小さい文字）
    //   refresh_in … 次に表示が変わる（受付が始まる・遅刻になる・受付が終わる）までの秒数（最大60秒）
    /** @return array{open: bool, lessons: list<array{title: string, sub: string}>, refresh_in: int} */
    private function header(Camera $camera, CarbonInterface $now): array
    {
        $today = $now->copy()->startOfDay();
        $lessons = $this->lessons->in($camera->classroom_id, $today);
        $day = Subject::DAYS[$today->dayOfWeekIso].'曜';

        $open = array_values(array_filter($lessons, fn (array $lesson) => $lesson['window']->statusAt($now) !== null));
        if ($open !== []) {
            $items = array_map(fn (array $lesson) => [
                'title' => $lesson['subject']->name,
                'sub' => "{$day}{$lesson['period']}限（{$this->windowLabel($lesson['window'], $now)}）",
            ], $open);
        } else {
            // 受付時間の外：次の授業を出す
            $next = collect($lessons)->first(fn (array $lesson) => $lesson['window']->opensAt->gt($now));
            $items = [[
                'title' => '受付時間外',
                'sub' => match (true) {
                    $next !== null => "次の授業は {$next['period']}限 {$next['subject']->name}（{$next['window']->opensAt->format('G:i')}から受付）",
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

    // この教室の、いま受付時間の授業のうち、この生徒が受けるもの
    // 1つもなければ、2つ目にその理由を返す
    //   message … 状態の行に出す文
    //   hint    … カメラの上の案内と、受付結果の表に出す文（名前は別に出るので、名前を入れない）
    /** @return array{list<array{subject: Subject, period: int, window: CheckinWindow, room_ids: list<int>}>, array{message: string, hint: string}|null} */
    private function lessonsOf(Student $student, Camera $camera): array
    {
        $open = array_values(array_filter(
            $this->lessons->forStudent($student, today()),
            fn (array $lesson) => $lesson['window']->statusAt(now()) !== null,
        ));
        $here = array_values(array_filter($open, fn (array $lesson) => in_array($camera->classroom_id, $lesson['room_ids'], true)));
        if ($here !== []) {
            return [$here, null];
        }

        // ほかの教室で授業があるなら、その教室を教える
        $elsewhere = collect($open)->first(fn (array $lesson) => $lesson['room_ids'] !== []);
        if ($elsewhere !== null) {
            $rooms = Classroom::whereKey($elsewhere['room_ids'])->orderBy('name')->pluck('name')->implode('・');
            $hint = "今の授業（{$elsewhere['period']}限 {$elsewhere['subject']->name}）は、{$rooms}です";

            return [[], ['message' => "{$student->name} さんの{$hint}。", 'hint' => $hint]];
        }

        $hint = 'この教室の今の授業の受講者ではありません';

        return [[], ['message' => "{$student->name} さんは、{$hint}。", 'hint' => $hint]];
    }

    // 記録済みの出席（授業の順番 => 出席）
    /**
     * @param  list<array{subject: Subject, period: int, window: CheckinWindow, room_ids: list<int>}>  $lessons
     * @return array<int, Attendance>
     */
    private function recordedFor(Student $student, array $lessons): array
    {
        $recorded = [];
        foreach ($lessons as $i => $lesson) {
            $attendance = Attendance::query()
                ->where('student_id', $student->id)
                ->where('subject_id', $lesson['subject']->id)
                ->where('date', today()->toDateString())
                ->where('period', $lesson['period'])
                ->first();
            if ($attendance !== null) {
                $recorded[$i] = $attendance;
            }
        }

        return $recorded;
    }

    // 出席を記録して、画面への返事を作る（記録済みの授業は上書きしない）
    //   $matchLogId … 顔認証の照合ログ（入校証のみのときは照合しないので null）
    /** @param list<array{subject: Subject, period: int, window: CheckinWindow, room_ids: list<int>}> $lessons */
    private function record(Student $student, array $lessons, string $method, ?int $matchLogId = null): JsonResponse
    {
        $created = [];
        $existing = [];
        foreach ($lessons as $i => $lesson) {
            // 出席（開始時刻まで）か遅刻（開始時刻を過ぎてから）。lessonsOf で受付時間の授業だけにしているが、念のため
            $status = $lesson['window']->statusAt(now());
            if ($status === null) {
                continue;
            }

            $attendance = Attendance::createOrFirst(
                ['student_id' => $student->id, 'subject_id' => $lesson['subject']->id, 'date' => today()->toDateString(), 'period' => $lesson['period']],
                ['status' => $status, 'method' => $method, 'match_log_id' => $matchLogId],
            );
            if ($attendance->wasRecentlyCreated) {
                $created[$i] = $attendance;
            } else {
                $existing[$i] = $attendance;
            }
        }

        return $this->result($student, $lessons, $created, $existing);
    }

    // 画面への返事（1つでも新しく記録したら recorded、どれも記録済みなら already）
    //   status_label … 「出席」「遅刻」。授業が2つ以上のときは「1限 遅刻・2限 出席」
    //   lesson_label … 受付結果の表の「授業」の欄（例：ITパスポート対策（1限））
    /**
     * @param  list<array{subject: Subject, period: int, window: CheckinWindow, room_ids: list<int>}>  $lessons
     * @param  array<int, Attendance>  $created
     * @param  array<int, Attendance>  $existing
     */
    private function result(Student $student, array $lessons, array $created, array $existing): JsonResponse
    {
        $shown = $created !== [] ? $created : $existing;
        $several = count($lessons) > 1;

        $statusLabel = collect($shown)
            ->map(fn (Attendance $attendance, int $i) => ($several ? "{$lessons[$i]['period']}限 " : '').$attendance->statusLabel())
            ->implode('・');
        $lessonLabel = collect($shown)
            ->map(fn (Attendance $attendance, int $i) => "{$lessons[$i]['subject']->name}（{$lessons[$i]['period']}限）")
            ->implode('・');

        return response()->json([
            'result' => $created !== [] ? 'recorded' : 'already',
            'student' => FaceMatcher::summary($student),
            'status_label' => $statusLabel,
            'lesson_label' => $lessonLabel,
            'message' => $created !== []
                ? "{$student->name} さんの{$lessonLabel}を「{$statusLabel}」で記録しました。"
                : "{$student->name} さんは{$lessonLabel}の記録済みです（{$statusLabel}）。",
        ]);
    }
}