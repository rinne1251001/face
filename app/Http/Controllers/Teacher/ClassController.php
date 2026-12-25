<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ConfirmReviews;
use App\Actions\Attendance\ManualChange;
use App\Enums\AttendanceStatus;
use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Concerns\ReportsManualChanges;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Concerns\UsesClock;
use App\Http\Controllers\Controller;
use App\Http\Requests\DateQueryRequest;
use App\Http\Requests\Teacher\ClassAttendanceRequest;
use App\Http\Requests\Teacher\ReviewAttendanceRequest;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Services\LessonClosing;
use App\Services\PastClass;
use App\Services\SchoolCalendar;
use App\Services\SubjectClassMap;
use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 受け持ちクラスの出席状況（その日の授業ごと）。担任も、表から出欠を変更できる
// 判定に使う「いま」は、1回のリクエストで1回だけ取る（$now。今日は $now の 0 時。UsesClock）
//   受付が終わったコマか・未来の日か・読み取り専用の年度か・入力の日付が今日までか を、すべてこの時刻で決める
//   （now()・today() をあちこちで呼ぶと、受付終了の分や 0 時ちょうどをまたいだときに、同じ画面の中で判定が食い違う）
//   日付は CarbonImmutable で扱う（変更できる Carbon は、addDay() などで元の日付まで書き換えてしまう）
class ClassController extends Controller
{
    use CurrentTeacher; // currentTeacher()（ログイン中の教師）
    use ReportsManualChanges; // withChangeResult()（表から変えた結果を、先生に知らせる）
    use UsesAcademicYear; // ensureEditable() / ensureDateEditable()（読み取り専用の年度は変更させない）
    use UsesClock; // now()・day()

    public function __construct(
        private readonly SubjectClassMap $classMap,
        protected readonly ClockInterface $clock, // いまの時刻（テストでは、固定した時計を結びつけられる。UsesClock::now() が読む）
    ) {}

    public function index(Request $request): View
    {
        $teacher = $this->currentTeacher($request);
        // 今年度の受け持ちクラスだけ
        $classes = $teacher->schoolClasses()
            ->where('school_classes.academic_year_id', AcademicYear::currentOrNewest()?->id)
            ->withCount('students')
            ->orderBy('name')
            ->get();

        return view('teacher.classes.index', compact('classes'));
    }

    public function show(DateQueryRequest $request, SchoolClass $schoolClass, SchoolCalendar $calendar, LessonClosing $closing): View
    {
        // 受け持ちのクラスかは、ルートの ->can('view', 'schoolClass')（SchoolClassPolicy）で確かめ済み
        $teacher = $this->currentTeacher($request);
        $now = $this->now(); // このリクエストの「今」は1回だけ取る
        $today = $now->startOfDay();

        $date = $request->filled('date') ? self::day($request->string('date')->toString()) : $today; // ?date= の形は DateQueryRequest で確かめてある
        $dayOfWeek = $date->dayOfWeekIso;

        // 表の行（クラスの生徒）・授業・列（授業 × 時限）・出席記録
        [
            'students' => $students, 'subjects' => $subjects, 'columns' => $columns, 'cells' => $cells,
            'attendances' => $attendances, 'held' => $held, 'offTimetable' => $offTimetable, 'away' => $away,
        ] = $this->tableFor($schoolClass, $date);

        // 記録がない生徒を「欠席」と表示するコマ（「授業ID-時限」の一覧）
        //   受付が終わっていて、出欠の記録が（このクラス以外の生徒も含めて）1件以上あるコマ
        //   記録が1件もないコマは、受付をしていないとみなして「未記録」のまま（出席一覧・分析と同じ）
        //   受付が終わったか：カメラ・先生の受付と、出席URL（あれば）の受付が、どちらも終わった（LessonClosing。その日の出席URLは1回で読む）
        $closing->preload($subjects->map(fn (Subject $subject): int => $subject->id)->all(), $date, $date);
        $closedLessons = [];
        foreach ($subjects as $subject) {
            foreach ($held[$subject->id] ?? [] as $period) {
                if ($closing->hasClosed($subject->id, $date, $period, $now)) {
                    $closedLessons[] = "{$subject->id}-{$period}";
                }
            }
        }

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
            'statusOptions' => AttendanceStatus::tableOptions(),
            'dayLabel' => Subject::DAYS[$dayOfWeek],
            'dayNote' => $calendar->dayNote($date),
            'students' => $students,
            'away' => $away, // その日に休学中・退学済みで、表に出していない生徒
            'subjects' => $subjects,
            'columns' => $columns, // ← これがなかったので $columns が未定義になっていた
            'attendances' => $attendances,
            'closedLessons' => $closedLessons,
            'cells' => $cells, // 出欠を出すセル（「生徒ID-授業ID-時限」 => true）
            'offTimetable' => $offTimetable, // いまの時間割にないが、出欠の記録があるので出しているコマ
            // 確認が必要な打刻（回線が切れていて、あとから届いたもの など）の ID。表のセルにも印を付ける
            //   「確認済みにする」では、この ID を送る（画面を開いたあとで届いた打刻まで、確認済みにしないため）
            'reviewIds' => $attendances->filter(fn (Attendance $attendance): bool => $attendance->needs_review)->pluck('id')->values()->all(),
            // 自分の担当授業なら、列の見出しから授業の画面へ移動できるようにする
            'mySubjectIds' => $teacher->subjects()->pluck('subjects.id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all(),
        ]);
    }

    // 担任が、遅れて届いた打刻（needs_review）をまとめて確認済みにする（この日の表に「要確認」と出ていた記録だけ。出欠は変えない）
    //   入力のチェック（日付は今日まで・画面に出ていた記録の ID）は ReviewAttendanceRequest
    public function review(ReviewAttendanceRequest $request, SchoolClass $schoolClass, ConfirmReviews $confirmReviews): RedirectResponse
    {
        // 受け持ちのクラスかは、ルートの ->can('manageAttendance', 'schoolClass')（SchoolClassPolicy）で確かめ済み
        $teacher = $this->currentTeacher($request);
        $today = $request->today(); // このリクエストの「今日」（入力の日付の確認と同じ。読み取り専用の年度の判定に使う）
        $date = $request->attendanceDate();
        $this->ensureEditable($schoolClass->academicYear, $today);
        $this->ensureDateEditable($date, $today);

        // 表に出ている記録（このクラスの生徒 × 表の列に出ている授業）だけ
        ['students' => $students, 'subjects' => $subjects] = $this->tableFor($schoolClass, $date);
        $count = $confirmReviews->handle(
            Attendance::query()
                ->where('date', $date->toDateString())
                ->whereIn('student_id', $students->pluck('id'))
                ->whereIn('subject_id', $subjects->pluck('id')),
            $request->attendanceIds(),
            $teacher,
        );

        return redirect()
            ->route('teacher.classes.show', ['schoolClass' => $schoolClass, 'date' => $date->toDateString()])
            ->with('status', $count > 0 ? "要確認の打刻を{$count}件、確認済みにしました。" : '確認済みにする打刻はありませんでした。');
    }

    // 担任が表から出欠を変更する（変更したセルだけが送られてくる）
    //   statuses[生徒ID][授業ID][時限] = present / absent / excused / late、または未記録（AttendanceStatus::UNRECORDED。記録を消して未記録に戻す）
    //   入力のチェック（日付は今日まで・出欠の値）は ClassAttendanceRequest
    public function update(ClassAttendanceRequest $request, SchoolClass $schoolClass, ApplyManualChanges $applyChanges): RedirectResponse
    {
        // 受け持ちのクラスかは、ルートの ->can('manageAttendance', 'schoolClass')（SchoolClassPolicy）で確かめ済み
        $teacher = $this->currentTeacher($request);
        $today = $request->today(); // このリクエストの「今日」（入力の日付の確認と同じ。読み取り専用の年度の判定に使う）
        $date = $request->attendanceDate();
        // 読み取り専用の年度の出欠は変更させない（クラスの年度と、その日の年度の両方）
        $this->ensureEditable($schoolClass->academicYear, $today);
        $this->ensureDateEditable($date, $today);

        // 変更してよいセル：この日の表に出ているもの（このクラスの生徒 × その生徒が受講する授業 × このクラスの時限）
        //   選択授業の列には授業がいくつか入っているので、その生徒が受けている授業のセルだけ。出欠の記録があるセルも、表に出しているので変えてよい
        ['cells' => $allowed] = $this->tableFor($schoolClass, $date);

        $changes = [];
        foreach ($request->statuses() as $studentId => $bySubject) {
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
                        expected: $request->shownStatus((int) $studentId, (int) $subjectId, (int) $period),
                    );
                }
            }
        }

        // 今の記録と違うものだけを書き換える（担当教師の画面と同じ ApplyManualChanges。ロック・再試行・変更の記録もそこでする）
        // 画面を開いたあとで記録が変わっていたセルは反映されないので、先生に知らせる（withChangeResult()）
        $result = $applyChanges->handle($changes, $teacher, $date);

        return $this->withChangeResult(
            redirect()->route('teacher.classes.show', ['schoolClass' => $schoolClass, 'date' => $date->toDateString()]),
            $result,
        );
    }

    // 表の行・授業・列（画面の表示と、変更してよいセルの確認の両方で使う）
    //   出欠の記録があるコマは、いまの時間割・受講生になくても出す（担当授業の出席一覧と同じ。Teacher\AttendanceController::rosterFor()）
    //     ・いまの時間割にない時限（あとから曜日や時限を変えた）… その日にその授業を受けていた生徒のセルを、全員分出す
    //       （記録が1件でもあるコマは行われた授業なので、このクラスの全員が欠席だったときも出す。分析の数え方と同じ）
    //     ・受けていないコマの記録（受講をやめた日の、やめる前の打刻・登録の間違いとして外した生徒の打刻 など）… 記録があるセルだけを出す
    //   students … その日にこのクラスにいた生徒（出席番号の順。年度の途中でクラスを替えた生徒は、いた間の日だけ。PastClass）
    //   subjects … 表の列に出ている授業
    //   columns  … 表の列（時限の順）。1列は [period（時限）, elective（選択授業の列か）, subjects（その列の授業）]
    //              ・クラスの授業：「授業 × 時限」で1列ずつ（3〜5限の授業なら3列）。subjects は1つ
    //              ・選択授業：同じ時限のものを1列にまとめる（見出しは「選択授業」。どの授業かは、生徒のセルに出す）
    //   cells    … 出欠を出す（変えてよい）セル。「生徒ID-授業ID-時限」 => true
    //              （年度の途中で受講を始めた・やめた授業は、受けていた日だけ。TakingPeriod）
    //   attendances … 表の生徒の、その日の出欠の記録。「生徒ID-授業ID-時限」 => 記録
    //   held     … その日に出欠の記録があるコマ（ほかのクラスの生徒の分も含む）。授業ID => 時限の一覧
    //   offTimetable … いまの時間割にないが、記録があるので出しているコマ（「国語 1限」の形。画面で知らせる）
    //   away     … その日に休学中・退学済みの生徒（表に出さない。出欠も変えられない）
    //   読み込む授業は、その日を含む年度の分だけ（ほかの年度の授業は、その日に授業がないので読まない）。
    //   授業ごとのクラスは SubjectClassMap（SQL 1本）で求める（授業ごとに受講生と在籍を読み込まない）
    /**
     * @return array{
     *     students: Collection<int, Student>,
     *     subjects: Collection<int, Subject>,
     *     columns: Collection<int, array{period: int, elective: bool, subjects: Collection<int, Subject>}>,
     *     cells: array<string, true>,
     *     attendances: Collection<string, Attendance>,
     *     held: array<int, list<int>>,
     *     offTimetable: list<string>,
     *     away: Collection<int, Student>,
     * }
     */
    private function tableFor(SchoolClass $schoolClass, CarbonImmutable $date): array
    {
        $yearId = AcademicYear::containing($date)?->id;
        $day = $date->toDateString();

        // その日のクラスの生徒と、それぞれがその日の年度に受けたことがある授業（途中でやめた授業も。その日の記録が残っているかもしれないため）
        $numbers = PastClass::membersOn($schoolClass, $day); // 生徒ID => 出席番号
        $students = Student::query()
            ->whereKey(array_keys($numbers))
            ->with([
                'takenSubjects' => fn (BelongsToMany $query) => $query->where('subjects.academic_year_id', $yearId),
                'takenSubjects.schedules',
                'takenSubjects.pastSchedules',
                'takenSubjects.academicYear',
            ])
            ->orderBy('id')
            ->get()
            // 出席番号を数値にして並べる（9 → 11 の順。未定の生徒は先頭）。同じ数値（9 と 09 など）は文字の順
            ->sortBy(static fn (Student $student): array => [(int) $numbers[$student->id], (string) $numbers[$student->id]])
            ->values();

        // その日に休学中・退学済みの生徒は、表から外す（その生徒だけが受ける選択授業の列も出さない）
        $awayIds = StudentLeave::awayOn($date, array_values($students->map(static fn (Student $student): int => $student->id)->all()));
        [$away, $students] = $students->partition(fn (Student $student) => in_array($student->id, $awayIds, true));
        $students = $students->values();

        // 表の生徒の、その日の出欠の記録
        $attendances = Attendance::query()
            ->where('date', $day)
            ->whereIn('student_id', $students->pluck('id'))
            ->get();

        // このクラスの誰かが受けたことがある授業と、受講の記録はないが出欠の記録がある授業
        // （1つの授業を1つのモデルにまとめてから、その日に受けるクラスの一覧を入れる）
        // （flatMap->takenSubjects と同じ意味。こう書くと、中身が Subject だと PHPStan に伝わる）
        $subjects = $students->flatMap(fn (Student $student) => $student->takenSubjects)->unique('id');
        $others = $attendances->pluck('subject_id')->unique()->diff($subjects->pluck('id'));
        if ($others->isNotEmpty()) {
            $subjects = $subjects->concat(Subject::query()->whereKey($others)->where('academic_year_id', $yearId)->with(['schedules', 'pastSchedules', 'academicYear'])->get());
        }
        $subjects = $this->classMap->apply($subjects->values(), $date);

        // その日に受けている生徒（授業ID => [生徒ID, …]）
        $takers = [];
        foreach ($students as $student) {
            foreach ($student->takenSubjects as $subject) {
                if (TakingPeriod::covers([TakingPeriod::of($subject->getRelation('pivot'))], $day)) {
                    $takers[$subject->id][] = $student->id;
                }
            }
        }

        // その日に記録がある生徒（授業ID => 時限 => [生徒ID, …]）
        $recorded = [];
        foreach ($attendances as $attendance) {
            $recorded[$attendance->subject_id][$attendance->period][] = $attendance->student_id;
        }

        // その日に記録がある時限（授業ID => [時限, …]。ほかのクラスの生徒の分も含む）
        $held = [];
        foreach (Attendance::query()->where('date', $day)->whereIn('subject_id', $subjects->pluck('id'))->distinct()->get(['subject_id', 'period']) as $lesson) {
            $held[$lesson->subject_id][] = $lesson->period;
        }

        // 「授業 × 時限」の一覧（3〜5限の授業なら3つ）と、出欠を出すセル
        /** @var list<array{subject: Subject, period: int}> $lessons */
        $lessons = [];
        $cells = [];
        $offTimetable = [];
        foreach ($subjects as $subject) {
            $timetable = $subject->periodsOn($date);
            $periods = array_unique([...$timetable, ...($held[$subject->id] ?? [])]);
            foreach ($periods as $period) {
                $planned = in_array($period, $timetable, true);
                // このクラスが受けるコマか（時間割にあるコマは、クラスの授業変更で受けない時限を除く。時間割にないコマは、受けている生徒がいれば）
                $takes = $planned
                    ? in_array($schoolClass->id, $subject->classIdsOn($date, $period), true)
                    : isset($takers[$subject->id]);
                $studentIds = [...($takes ? $takers[$subject->id] ?? [] : []), ...($recorded[$subject->id][$period] ?? [])];
                if (! $takes && $studentIds === []) {
                    continue;
                }

                $lessons[] = ['subject' => $subject, 'period' => $period];
                foreach ($studentIds as $studentId) {
                    $cells["{$studentId}-{$subject->id}-{$period}"] = true;
                }
                if (! $planned) {
                    $offTimetable[] = "{$subject->name} {$period}限";
                }
            }
        }

        // クラスの授業（授業の画面の「クラス」で、このクラスを選んだ授業）。それ以外は「選択授業」
        $classSubjectIds = $schoolClass->subjects()->pluck('subjects.id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all();

        // 表の列：時限の順。同じ時限の中は、クラスの授業（授業名の順）→ 選択授業（1列にまとめる）
        /** @var list<array{period: int, elective: bool, subjects: Collection<int, Subject>}> $columns */
        $columns = [];
        foreach (collect($lessons)->groupBy('period')->sortKeys() as $period => $items) {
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

        return [
            'students' => $students,
            'subjects' => collect($lessons)->map(static fn (array $lesson): Subject => $lesson['subject'])->unique('id')->values(),
            'columns' => collect($columns),
            'cells' => $cells,
            'attendances' => $attendances->toBase()->keyBy(static fn (Attendance $attendance): string => "{$attendance->student_id}-{$attendance->subject_id}-{$attendance->period}"),
            'held' => $held,
            'offTimetable' => $offTimetable,
            'away' => $away->values(),
        ];
    }
}
