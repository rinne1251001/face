<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ConfirmReviews;
use App\Actions\Attendance\ManualChange;
use App\Enums\AttendanceStatus;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Services\CheckinWindow;
use App\Services\SchoolCalendar;
use App\Services\SubjectClassMap;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 受け持ちクラスの出席状況（その日の授業ごと）。担任も、表から出欠を変更できる
// 判定に使う「いま」は、1回のリクエストで1回だけ取る（$now。今日は $now の 0 時）
//   受付が終わったコマか・未来の日か・読み取り専用の年度か・入力の日付が今日までか を、すべてこの時刻で決める
//   （now()・today() をあちこちで呼ぶと、受付終了の分や 0 時ちょうどをまたいだときに、同じ画面の中で判定が食い違う）
//   日付は CarbonImmutable で扱う（変更できる Carbon は、addDay() などで元の日付まで書き換えてしまう）
class ClassController extends Controller
{
    use UsesAcademicYear; // ensureEditable() / ensureDateEditable()（読み取り専用の年度は変更させない）

    // 表の選択肢の順（未記録（AttendanceStatus::UNRECORDED）は先頭に別で出す）
    private const STATUS_ORDER = ['present', 'absent', 'excused', 'late'];

    public function __construct(
        private readonly SubjectClassMap $classMap,
        private readonly ClockInterface $clock, // いまの時刻（テストでは、固定した時計を結びつけられる）
    ) {}

    public function index(Request $request): View
    {
        $teacher = $request->user('teacher');
        // 今年度の受け持ちクラスだけ
        $classes = $teacher->schoolClasses()
            ->where('school_classes.academic_year_id', AcademicYear::currentOrNewest()?->id)
            ->withCount('students')
            ->orderBy('name')
            ->get();

        return view('teacher.classes.index', compact('classes'));
    }

    public function show(Request $request, SchoolClass $schoolClass, SchoolCalendar $calendar): View
    {
        // 受け持ちのクラスかは、ルートの ->can('view', 'schoolClass')（SchoolClassPolicy）で確かめ済み
        $teacher = $request->user('teacher');
        $now = $this->now(); // このリクエストの「今」は1回だけ取る
        $today = $now->startOfDay();

        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $request->filled('date') ? self::day($request->string('date')->toString()) : $today;
        $dayOfWeek = $date->dayOfWeekIso;

        // 表の行（クラスの生徒）・授業・列（授業 × 時限）
        [$students, $subjects, $columns, $away] = $this->tableFor($schoolClass, $date);

        // 「生徒ID-授業ID-時限」 => 出席記録
        $attendances = Attendance::query()
            ->where('date', $date->toDateString())
            ->whereIn('student_id', $students->pluck('id'))
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->get()
            ->keyBy(fn ($a) => "{$a->student_id}-{$a->subject_id}-{$a->period}");

        // 記録がない生徒を「欠席」と表示するコマ（「授業ID-時限」の一覧）
        //   受付が終わっていて、出欠の記録が（このクラス以外の生徒も含めて）1件以上あるコマ
        //   記録が1件もないコマは、受付をしていないとみなして「未記録」のまま（出席一覧・分析と同じ）
        $closedLessons = Attendance::query()
            ->where('date', $date->toDateString())
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->distinct()
            ->get(['subject_id', 'period'])
            ->filter(fn ($a) => CheckinWindow::for($date, (int) $a->period)->hasClosed($now))
            ->map(fn ($a) => "{$a->subject_id}-{$a->period}")
            ->values()
            ->all();

        // 出欠を変更できる日か（未来の日と、読み取り専用の年度（クラスの年度・その日の年度）は変更できない）
        $lockedYear = collect([$schoolClass->academicYear, AcademicYear::containing($date)])
            ->first(fn (?AcademicYear $year) => $year !== null && ! $year->isEditable($today));
        $lockReason = match (true) {
            $date->greaterThan($today) => '未来の日付の出欠は、まだ変更できません。',
            $lockedYear !== null => "{$lockedYear->label}は読み取り専用のため、出欠を変更できません。",
            default => null,
        };

        return view('teacher.classes.show', [
            'schoolClass' => $schoolClass,
            'date' => $date,
            'isToday' => $date->equalTo($today), // 「今日」へ戻るリンクを出すか
            'lockReason' => $lockReason, // null なら変更できる
            // 表の選択肢（値 => 表示）。未記録（AttendanceStatus::UNRECORDED）の表示は、コマごとに画面で決める
            'statusOptions' => array_combine(self::STATUS_ORDER, array_map(fn ($key) => AttendanceStatus::from($key)->label(), self::STATUS_ORDER)),
            'dayLabel' => Subject::DAYS[$dayOfWeek],
            'dayNote' => $calendar->dayNote($date),
            'students' => $students,
            'away' => $away, // その日に休学中・退学済みで、表に出していない生徒
            'subjects' => $subjects,
            'columns' => $columns, // ← これがなかったので $columns が未定義になっていた
            'attendances' => $attendances,
            'closedLessons' => $closedLessons,
            // 確認が必要な打刻（回線が切れていて、あとから届いたもの）の数。表のセルにも印を付ける
            'reviewCount' => $attendances->filter(fn (Attendance $attendance): bool => $attendance->needs_review)->count(),
            // 自分の担当授業なら、列の見出しから授業の画面へ移動できるようにする
            'mySubjectIds' => array_map('intval', $teacher->subjects()->pluck('subjects.id')->all()),
        ]);
    }

    // 担任が、遅れて届いた打刻（needs_review）をまとめて確認済みにする（この日の表に出ている記録だけ。出欠は変えない）
    public function review(Request $request, SchoolClass $schoolClass, ConfirmReviews $confirmReviews): RedirectResponse
    {
        // 受け持ちのクラスかは、ルートの ->can('manageAttendance', 'schoolClass')（SchoolClassPolicy）で確かめ済み
        $teacher = $request->user('teacher');
        $today = $this->now()->startOfDay(); // このリクエストの「今日」は1回だけ取る（入力の日付の確認と、読み取り専用の年度の判定）

        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()]]);
        $date = self::day($data['date']);
        $this->ensureEditable($schoolClass->academicYear, $today);
        $this->ensureDateEditable($date, $today);

        // 表に出ている記録（このクラスの生徒 × この日に授業がある、受講している授業）だけ
        [$students, $subjects] = $this->tableFor($schoolClass, $date);
        $count = $confirmReviews->handle(
            Attendance::query()
                ->where('date', $date->toDateString())
                ->whereIn('student_id', $students->pluck('id'))
                ->whereIn('subject_id', $subjects->pluck('id')),
            $teacher,
        );

        return redirect()
            ->route('teacher.classes.show', ['schoolClass' => $schoolClass, 'date' => $date->toDateString()])
            ->with('status', $count > 0 ? "要確認の打刻を{$count}件、確認済みにしました。" : '確認済みにする打刻はありませんでした。');
    }

    // 担任が表から出欠を変更する（変更したセルだけが送られてくる）
    //   statuses[生徒ID][授業ID][時限] = present / absent / excused / late、または未記録（AttendanceStatus::UNRECORDED。記録を消して未記録に戻す）
    public function update(Request $request, SchoolClass $schoolClass, ApplyManualChanges $applyChanges): RedirectResponse
    {
        // 受け持ちのクラスかは、ルートの ->can('manageAttendance', 'schoolClass')（SchoolClassPolicy）で確かめ済み
        $teacher = $request->user('teacher');
        $today = $this->now()->startOfDay(); // このリクエストの「今日」は1回だけ取る（入力の日付の確認と、読み取り専用の年度の判定）

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'statuses' => ['nullable', 'array'],
            'statuses.*' => ['array'],
            'statuses.*.*' => ['array'],
            'statuses.*.*.*' => ['required', Rule::in(AttendanceStatus::formValues())],
        ], [
            'date.before_or_equal' => '未来の日付の出欠は、まだ変更できません。',
            'statuses.*.*.*.in' => '出欠の選び方が正しくありません。',
        ]);
        $date = self::day($data['date']);
        // 読み取り専用の年度の出欠は変更させない（クラスの年度と、その日の年度の両方）
        $this->ensureEditable($schoolClass->academicYear, $today);
        $this->ensureDateEditable($date, $today);

        // 変更してよいセル：この日の表に出ているもの（このクラスの生徒 × その生徒が受講する授業 × このクラスの時限）
        //   選択授業の列には授業がいくつか入っているので、その生徒が受けている授業のセルだけ
        [$students, , $columns] = $this->tableFor($schoolClass, $date);
        $allowed = [];
        foreach ($students as $student) {
            foreach ($columns as ['subjects' => $columnSubjects, 'period' => $period]) {
                foreach ($columnSubjects as $subject) {
                    if ($student->subjects->contains('id', $subject->id)) {
                        $allowed["{$student->id}-{$subject->id}-{$period}"] = true;
                    }
                }
            }
        }

        $changes = [];
        foreach ($data['statuses'] ?? [] as $studentId => $bySubject) {
            foreach ($bySubject as $subjectId => $byPeriod) {
                foreach ($byPeriod as $period => $status) {
                    if (! isset($allowed["{$studentId}-{$subjectId}-{$period}"])) {
                        throw ValidationException::withMessages([
                            'statuses' => 'この日の表にない授業・時限が含まれていたため、反映しませんでした。表が変わっています。確認してから、もう一度反映してください。',
                        ]);
                    }
                    $changes[] = new ManualChange(
                        studentId: (int) $studentId,
                        subjectId: (int) $subjectId,
                        period: (int) $period,
                        status: AttendanceStatus::fromForm((string) $status),
                    );
                }
            }
        }

        // 今の記録と違うものだけを書き換える（担当教師の画面と同じ ApplyManualChanges。ロック・再試行・変更の記録もそこでする）
        $count = $applyChanges->handle($changes, $teacher, $date);

        return redirect()
            ->route('teacher.classes.show', ['schoolClass' => $schoolClass, 'date' => $date->toDateString()])
            ->with('status', $count > 0 ? "出欠を{$count}件変更しました。" : '変更はありませんでした。');
    }

    // 表の行・授業・列（画面の表示と、変更してよいセルの確認の両方で使う）
    //   students … クラスの生徒（出席番号の順）。それぞれが受講している、その日の年度の授業（subjects）も読み込む
    //   subjects … このクラスの誰かが受講していて、その日に授業があるもの
    //   columns  … 表の列（時限の順）。1列は [period（時限）, elective（選択授業の列か）, subjects（その列の授業）]
    //              ・クラスの授業：「授業 × 時限」で1列ずつ（3〜5限の授業なら3列）。subjects は1つ
    //              ・選択授業：同じ時限のものを1列にまとめる（見出しは「選択授業」。どの授業かは、生徒のセルに出す）
    //   away     … その日に休学中・退学済みの生徒（表に出さない。出欠も変えられない）
    //   読み込む授業は、その日を含む年度の分だけ（ほかの年度の授業は、その日に授業がないので読まない）。
    //   授業ごとのクラスは SubjectClassMap（SQL 1本）で求める（授業ごとに受講生と在籍を読み込まない）
    /** @return array{0: Collection<int, Student>, 1: Collection<int, Subject>, 2: Collection<int, array{period: int, elective: bool, subjects: Collection<int, Subject>}>, 3: Collection<int, Student>} */
    private function tableFor(SchoolClass $schoolClass, CarbonImmutable $date): array
    {
        $yearId = AcademicYear::containing($date)?->id;

        // クラスの生徒と、それぞれがその日の年度に受講している授業
        $students = $schoolClass->students()
            ->with([
                'subjects' => fn ($query) => $query->where('subjects.academic_year_id', $yearId),
                'subjects.schedules',
                'subjects.academicYear',
            ])
            ->orderByRaw(Enrollment::ATTEND_NUMBER_AS_NUMBER) // 出席番号を数値に変換して並べる（9 → 11 の順）
            ->orderBy('attend_number')                        // 同じ数値（9 と 09 など）は文字の順
            ->get();

        // その日に休学中・退学済みの生徒は、表から外す（その生徒だけが受ける選択授業の列も出さない）
        $awayIds = StudentLeave::awayOn($date, array_values($students->map(static fn (Student $student): int => $student->id)->all()));
        [$away, $students] = $students->partition(fn (Student $student) => in_array($student->id, $awayIds, true));
        $students = $students->values();

        // このクラスの誰かが受講している授業（1つの授業を1つのモデルにまとめてから、クラスの一覧を入れる）
        // （flatMap->subjects と同じ意味。こう書くと、中身が Subject だと PHPStan に伝わる）
        $subjects = $this->classMap->apply(
            $students->flatMap(fn (Student $student) => $student->subjects)->unique('id')->values(),
        );
        // その日に授業があるものに絞る
        $subjects = $subjects->filter(fn (Subject $subject) => $subject->periodsOn($date) !== [])->values();

        // 「授業 × 時限」の一覧（3〜5限の授業なら3つ）
        // （クラスの授業変更で、このクラスが受けない時限は出さない）
        $lessons = $subjects
            ->flatMap(fn ($subject) => collect($subject->periodsOn($date))
            ->filter(fn ($period) => in_array($schoolClass->id, $subject->classIdsOn($date, $period), true))
            ->map(fn ($period) => ['subject' => $subject, 'period' => $period]));

        // クラスの授業（授業の画面の「クラス」で、このクラスを選んだ授業）。それ以外は「選択授業」
        $classSubjectIds = $schoolClass->subjects()->pluck('subjects.id')->map(fn ($id) => (int) $id)->all();

        // 表の列：時限の順。同じ時限の中は、クラスの授業（授業名の順）→ 選択授業（1列にまとめる）
        /** @var list<array{period: int, elective: bool, subjects: Collection<int, Subject>}> $columns */
        $columns = [];
        foreach ($lessons->groupBy('period')->sortKeys() as $period => $items) {
            [$classLessons, $electives] = $items->partition(fn (array $item) => in_array($item['subject']->id, $classSubjectIds, true));
            foreach ($classLessons->sortBy(fn (array $item) => $item['subject']->name) as $item) {
                $columns[] = ['period' => (int) $period, 'elective' => false, 'subjects' => collect([$item['subject']])];
            }
            if ($electives->isNotEmpty()) {
                $columns[] = [
                    'period' => (int) $period,
                    'elective' => true,
                    'subjects' => $electives->map(fn (array $item) => $item['subject'])->sortBy('name')->values(),
                ];
            }
        }

        return [$students, $subjects, collect($columns), $away->values()];
    }

    // いまの時刻（判定に使う「いま」。1回のリクエストで1回だけ呼んで、変数に入れて使う）
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }

    // 'Y-m-d' の文字列を、その日の 0 時にする（入力のチェックで date_format:Y-m-d を確かめたあとの値を渡す）
    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->startOfDay();
    }
}