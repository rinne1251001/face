<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Actions\Checkin\RecordAttendance;
use App\Enums\AttendanceMethod;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\MatchLog;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinOutcome;
use App\Services\Checkin\CheckinResponse;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\LessonSlot;
use App\Services\CheckinWindow;
use App\Services\Face\FaceIndex;
use App\Services\Face\LivenessCheck;
use App\Services\FaceMatcher;
use App\Services\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 出席受付（記録するのは今日の日付だけ）
// 流れ：入校証をかざす（card）→ 画面に持ち主の名前を出す → 顔認証で本人か確かめて記録する（store）
// 入校証を使わない受付（顔認証だけ）のときは、store だけが呼ばれる
// 顔認証をしない受付（入校証だけ）のときは、card だけが呼ばれ、card でそのまま記録する（card_only）
// 出席・遅刻の判定に使う時刻は、1回の受付で1つだけ（CheckinTime が決める $occurred->at）。カメラの受付と同じ
class CheckinController extends Controller
{
    // バリデーションで出すメッセージ
    private const MESSAGES = [
        'idm.required' => '入校証を読み取れませんでした。もう一度かざしてください。',
        'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
        // 今日この時限にこの授業がない（祝日・休校・日曜・授業の期間の外・過去の年度の授業・全クラスが授業変更でやめた時限）
        'period.in' => '今日のこの時限に、この授業はありません。出席は記録できません。',
        'captured_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
        // なりすまし対策の値がない（なりすまし対策を入れる前の古い画面から送られた）
        'real.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
        'live.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
    ];

    public function __construct(private readonly CheckinTime $checkinTime) {}

    // 受付の画面（カメラと、入校証リーダー）
    public function show(Request $request, Subject $subject, SchoolCalendar $calendar): View
    {
        abort_unless($request->user('teacher')->teachesSubject($subject), 403, 'この授業の担当ではありません。');

        $today = today();
        $period = $subject->periodOrFirst($request->query('period'), $today); // ?period=数字 で何限の受付かを指定
        // この時限にこの授業を受けるクラス（クラスごとの授業変更を反映。今日この授業がなければ空）
        $classIds = $subject->periodsOn($today) !== [] ? $subject->classIdsOn($today, $period) : [];

        return view('teacher.subjects.checkin', [
            'subject' => $subject,
            'today' => $today,
            'period' => $period, // ← これがないと受付画面が「Undefined variable $period」になる
            'window' => CheckinWindow::for($today, $period), // 受付時間（出席・遅刻になる時刻）
            'periods' => $subject->periodsFor($today), // 切り替えられる時限
            'wrongDay' => $subject->periodsOn($today) === [], // 今日はこの授業がない（祝日・休校・曜日違い）
            'dayNote' => $calendar->dayNote($today),            // 例：祝日（文化の日）
            // 受講者の人数（クラスの授業変更で、この時限に受けないクラスの生徒は数えない。クラスが未定の生徒は数える）
            'studentCount' => $classIds !== []
                ? $subject->students()
                    ->whereHas('enrollments', fn ($e) => $e
                        ->where('academic_year_id', $subject->academic_year_id)
                        ->where(fn ($e) => $e->whereIn('school_class_id', $classIds)->orWhereNull('school_class_id')))
                    ->count()
                : $subject->students()->count(),
            'recordedCount' => $this->recordedCount($subject, $period, CarbonImmutable::instance($today)),
        ]);
    }

    // 入校証がかざされたとき：持ち主を調べて、顔認証に進めるかを返す（出席はまだ記録しない）
    // 入校証のみの受付（card_only が true）のときは、顔認証をしないで、ここで出席を記録する
    // 担当の授業かは、ルートの ->can('takeAttendance', 'subject') で確かめ済み
    public function card(Request $request, Subject $subject, RecordAttendance $record): JsonResponse
    {
        $receivedAt = CarbonImmutable::now(); // このリクエストの「今」は1回だけ取る

        $validated = $request->validate([
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            // 何限の出席か（受付画面の URL の ?period= で送られてくる）
            'period' => ['required', 'integer', Rule::in($subject->periodsOn($receivedAt->startOfDay()))],
            // 入校証のみの受付か（受付画面で「入校証のみ」に切り替えたときに true が送られてくる）
            'card_only' => ['sometimes', 'boolean'],
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT],
            'request_id' => ['nullable', 'uuid'],                         // 再送を見分けるキー
        ], self::MESSAGES);

        $occurred = $this->checkinTime->resolve(
            $request->filled('captured_at') ? $request->string('captured_at')->toString() : null,
            $receivedAt,
        );
        $slot = $this->slotFor($subject, $request->integer('period'), $occurred->at);

        // 0. 受付時間か（受付時間の外は、顔認証に進ませない。入校証のみのときも記録しない）
        if ($slot->window->statusAt($occurred->at) === null) {
            return response()->json(['result' => 'closed', 'message' => $this->closedMessage($slot, $occurred->at)]);
        }

        // 1. 登録されている入校証か
        //    （はじめて読み取った入校証を、ここで登録することはしない。登録は管理者の「入校証の照合・登録」でする）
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

        // 2. この授業（この時限）の受講者か
        $notEnrolled = $this->notEnrolledMessage($subject, $student, $slot->period);
        if ($notEnrolled !== null) {
            return response()->json(['result' => 'not_enrolled', 'student' => CheckinResponse::student($student), 'message' => $notEnrolled]);
        }

        // 3. 入校証のみの受付なら、顔認証をしないで、ここで記録する（記録の方法は card）
        //    「記録済みか」の確認より先に置く。同じ request_id の再送は「記録しました」のまま返る
        if ($request->boolean('card_only')) {
            $requestId = $request->filled('request_id') ? $request->string('request_id')->toString() : (string) Str::uuid();
            $outcome = $record->handle($student, [$slot], AttendanceMethod::Card, $occurred, $requestId);

            return response()->json(CheckinResponse::from($outcome) + [
                'recorded_count' => $this->recordedCount($subject, $slot->period, $occurred->at),
            ]);
        }

        // 4. 今日のこの時限にすでに記録があれば、顔認証はしない
        $attendance = Attendance::query()
            ->where('student_id', $student->id)
            ->where('subject_id', $subject->id)
            ->where('date', $occurred->at->toDateString())
            ->where('period', $slot->period)
            ->first();
        if ($attendance !== null) {
            return response()->json(CheckinResponse::from(
                new CheckinOutcome($student, [], [['slot' => $slot, 'attendance' => $attendance]]),
            ));
        }

        // 5. 顔認証へ進む
        return response()->json([
            'result' => 'ready',
            'student' => CheckinResponse::student($student),
            'message' => "{$student->name} さんの入校証です。カメラの正面に立ってください。",
        ]);
    }

    // 顔の特徴量を受け取り、照合して出席を記録する（カメラの受付と同じ部品を使う）
    // 入校証をかざしたあとの顔認証では、その入校証の IDm も一緒に送られてくる（顔が入校証の持ち主と同じときだけ記録する）
    public function store(Request $request, Subject $subject, FaceIndex $faceIndex, LivenessCheck $liveness, RecordAttendance $record): JsonResponse
    {
        $receivedAt = CarbonImmutable::now(); // このリクエストの「今」は1回だけ取る

        /** @var Teacher $teacher ルートの auth:teacher と ->can() で確かめ済み */
        $teacher = $request->user('teacher');

        $request->validate([
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],
            'real' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：本物の顔らしさ（Human の antispoof）
            'live' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：生きた顔らしさ（Human の liveness）
            'period' => ['required', 'integer', Rule::in($subject->periodsOn($receivedAt->startOfDay()))],
            'idm' => ['nullable', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT],
            'request_id' => ['nullable', 'uuid'],
        ], self::MESSAGES);

        $occurred = $this->checkinTime->resolve(
            $request->filled('captured_at') ? $request->string('captured_at')->toString() : null,
            $receivedAt,
        );
        $requestId = $request->filled('request_id') ? $request->string('request_id')->toString() : (string) Str::uuid();
        $slot = $this->slotFor($subject, $request->integer('period'), $occurred->at);

        // 0. 受付時間か（判定する時刻は $occurred->at の1つだけ）
        if ($slot->window->statusAt($occurred->at) === null) {
            return response()->json(['result' => 'closed', 'message' => $this->closedMessage($slot, $occurred->at)]);
        }

        // 1. 入校証の持ち主（入校証を使わない受付のときは null）
        $cardStudent = null;
        if ($request->filled('idm')) {
            $cardStudent = StudentCard::usable()
                ->where('idm', StudentCard::normalizeIdm($request->string('idm')->toString()))
                ->first()
                ?->student;
            if ($cardStudent === null || ! $cardStudent->is_active) {
                return response()->json(['result' => 'unknown_card', 'message' => '登録されていない（または使えない）入校証です。']);
            }
        }

        // 1-2. なりすまし対策：写真・スマホの画面・録画ではないか（ブラウザの判定を、サーバーの基準でも確かめる）
        //      照合はしないが、だれの入校証で試されたかを残すため、照合ログは書く
        $modelVersion = $request->string('model_version')->toString();
        $scores = ['real_score' => $request->float('real'), 'live_score' => $request->float('live')];
        if (! $liveness->passes($scores['real_score'], $scores['live_score'])) {
            MatchLog::query()->createOrFirst(
                ['request_id' => $requestId],
                ['student_id' => $cardStudent?->id, 'accepted' => false, 'spoof' => true, 'model_version' => $modelVersion, 'teacher_id' => $teacher->id] + $scores,
            );

            return response()->json([
                'result' => 'spoof',
                'student' => $cardStudent !== null ? CheckinResponse::student($cardStudent) : null,
                'message' => '写真や画面ではなく、本人がカメラの前に立ってください。',
            ]);
        }

        // 2. 照合：入校証あり → 持ち主と「この授業の受講者」だけ ／ 入校証なし → 上位5人に絞ってから
        $query = FaceMatcher::toUnitVector($request->input('embedding'));
        $result = $cardStudent !== null
            ? $faceIndex->verify($cardStudent, $query, $this->rivalIds($subject, $cardStudent))
            : $faceIndex->identify($query);

        // 同じ request_id の再送なら、照合ログは増やさない
        $log = MatchLog::query()->createOrFirst(
            ['request_id' => $requestId],
            $result->toLogAttributes() + $scores + [
                'model_version' => $modelVersion,
                'teacher_id' => $teacher->id,
            ],
        );

        $student = match (true) {
            ! $result->accepted => null,
            $cardStudent !== null => $cardStudent,
            default => Student::with('currentEnrollment.schoolClass')->find($result->bestStudentId),
        };
        if ($student === null) {
            return response()->json($cardStudent !== null
                ? ['result' => 'mismatch', 'student' => CheckinResponse::student($cardStudent), 'message' => "入校証の持ち主（{$cardStudent->name} さん）の顔と一致しませんでした。"]
                : ['result' => 'unknown', 'message' => '登録されている生徒と一致しませんでした。']);
        }

        // 3. この授業・この時限の受講者か
        $notEnrolled = $this->notEnrolledMessage($subject, $student, $slot->period);
        if ($notEnrolled !== null) {
            return response()->json(['result' => 'not_enrolled', 'student' => CheckinResponse::student($student), 'message' => $notEnrolled]);
        }

        // 4. 記録（再送は「記録しました」、別の受付で記録済みなら「記録済み」、境目をまたいだら closed）
        $outcome = $record->handle(
            $student,
            [$slot],
            $cardStudent !== null ? AttendanceMethod::CardFace : AttendanceMethod::Face,
            $occurred,
            $requestId,
            $log->id,
        );

        return response()->json(CheckinResponse::from($outcome) + [
            'recorded_count' => $this->recordedCount($subject, $slot->period, $occurred->at),
        ]);
    }

    private function slotFor(Subject $subject, int $period, CarbonImmutable $at): LessonSlot
    {
        return new LessonSlot($subject, $period, CheckinWindow::for($at->startOfDay(), $period));
    }

    // 入校証の持ち主と比べる相手：この授業の受講者（持ち主は除く）
    /** @return list<int> */
    private function rivalIds(Subject $subject, Student $owner): array
    {
        return array_values($subject->students()
            ->whereKeyNot($owner->id)
            ->pluck('students.id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    // その日・その時限に記録済みの人数（画面の「◯ / ◯人」）
    private function recordedCount(Subject $subject, int $period, CarbonImmutable $at): int
    {
        return $subject->attendances()
            ->where('date', $at->toDateString())
            ->where('period', $period)
            ->count();
    }

    // 受付時間の外のときに、画面に出す文（$at … その受付の $occurred->at）
    private function closedMessage(LessonSlot $slot, CarbonImmutable $at): string
    {
        return $slot->window->hasOpened($at)
            ? "{$slot->period}限の受付は終わりました（{$slot->window->closesAt->format('G:i')}まで）。出席一覧から手動で登録してください。"
            : "{$slot->period}限の受付は {$slot->window->opensAt->format('G:i')} からです。";
    }

    // この生徒が、この授業のこの時限を受けないときは、その理由を返す（受けるなら null）
    private function notEnrolledMessage(Subject $subject, Student $student, int $period): ?string
    {
        // この授業の受講者ではない
        if (! $subject->students()->whereKey($student->id)->exists()) {
            return "{$student->name} さんはこの授業の受講者ではありません。";
        }

        // 受講者だが、クラスの授業変更で、この時限はこの授業を受けないクラスの生徒
        // （生徒のクラスは、この授業の年度の在籍で決まる。クラスが未定の生徒は止めない）
        $classIds = $subject->classIdsOn(today(), $period);
        $classId = $student->enrollmentFor($subject->academicYear)?->school_class_id;
        if ($subject->periodsOn(today()) !== [] && $classIds !== [] && $classId !== null && ! in_array($classId, $classIds, true)) {
            return "{$student->name} さんのクラスは、授業変更のため、この時限はこの授業がありません。";
        }

        return null;
    }
}