<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Concerns\ShowsWeekCalendar;
use App\Http\Controllers\Controller;
use App\Http\Requests\DateQueryRequest;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Policies\StudentPolicy;
use App\Services\ArrivalTimes;
use App\Services\AttendanceRecord;
use App\Services\AttendanceStats;
use App\Services\LessonPlaces;
use App\Services\SimilarLeavers;
use App\Services\SubjectClassMap;
use App\Services\TakingPeriod;
use App\Services\WeekTimetable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 受け持ちクラス・担当授業の分析（出席率）
// 出席率の数え方は AttendanceStats にまとめてある
// AttendanceStats は、画面ごと（アクションの引数）で受け取る。コンストラクタで受け取ると、
// コントローラーが使い回されたとき（Octane など）に、前のリクエストの集計結果が残ってしまうため
class AnalysisController extends Controller
{
    use CurrentTeacher; // currentTeacher()（ログイン中の教師）
    use ShowsWeekCalendar; // calendarWeek()（カレンダーの表示する週）

    public function __construct(
        protected readonly ClockInterface $clock, // いまの時刻（カレンダーの「今週」。テストでは、固定した時計を結びつけられる）
    ) {}

    // 一覧画面：受け持ちクラスごとの月別の出席率と今日の出欠、担当授業ごとの月別の出席率
    public function index(Request $request, AttendanceStats $stats): View
    {
        $teacher = $this->currentTeacher($request);
        $year = AcademicYear::currentOrNewest(); // 今年度の受け持ちクラス・担当授業だけ
        $classes = $teacher->schoolClasses()->where('school_classes.academic_year_id', $year?->id)->orderBy('name')->get();
        $subjects = $teacher->subjects()->where('subjects.academic_year_id', $year?->id)->with('schedules')->orderBySchedule()->get();
        $months = $year ? AttendanceStats::yearMonths($year) : [];

        // クラスID => ['points' => 折れ線グラフの点, 'today' => 今日の出欠の数]
        //   「今日」は、集計と同じ時刻（$stats->now()）で決める（集計の「今日の分」と食い違わないように）
        $today = $stats->now()->toDateString();
        $classCharts = [];
        foreach ($classes as $class) {
            $records = $stats->forClass($class);
            $classCharts[$class->id] = [
                'points' => AttendanceStats::monthlyPoints($records, $months),
                'today' => AttendanceStats::summarize($records->where('date', $today)),
            ];
        }

        // 授業ID => 折れ線グラフの点
        $subjectCharts = [];
        foreach ($subjects as $subject) {
            $subjectCharts[$subject->id] = AttendanceStats::monthlyPoints($stats->forSubject($subject), $months);
        }

        return view('teacher.analyses.index', compact('classes', 'subjects', 'classCharts', 'subjectCharts'));
    }

    // クラスの詳細：学科・担任・クラス全体の出席率、月別の出欠の内訳の推移（グラフ）、生徒ごと・時限ごとの、月別の出席率と、これまでの出席（生徒 × 授業があった日の時限）
    //   これまでの出席は、カレンダーと同じ週（?date=）の分。週の移り方もカレンダーと同じ ◀ 今週 ▶（partials.week-nav）
    //   これまでの出席の ◀・▶・カレンダーから移ったとき（?tab=history が付く）は、「これまでの出席」のタブを開いた状態にする（$tab）
    public function showClass(DateQueryRequest $request, SchoolClass $class, AttendanceStats $stats, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places): View
    {
        // 受け持ちのクラスかは、ルートの ->can('view', 'class')（SchoolClassPolicy）で確かめ済み
        $students = $class->students()
            ->orderByRaw(Enrollment::ATTEND_NUMBER_AS_NUMBER) // 出席番号を数値に変換して並べる（9 → 11 の順）
            ->orderBy('attend_number')                        // 同じ数値（9 と 09 など）は文字の順
            ->orderBy('student_number')
            ->get();
        $records = $stats->forClass($class);
        $months = AttendanceStats::monthsSoFar($class->academicYear, $stats->now());

        // クラスの1週間のカレンダー（管理者のクラスの詳細と同じ。このクラスの年度の授業のうち、このクラスが受ける時限だけ）
        //   授業変更で、ふだんは受けない授業に移ってくることもあるので、年度の授業を全部渡して、クラスで絞り込む
        //   どのクラスの授業かは、SubjectClassMap で SQL 1本で求める（受講生と在籍を読み込まない）
        $calendar = $this->calendarWeek($request, $class->academicYear); // 表示する週（このクラスの年度のあいだだけ）
        $yearSubjects = $classMap->apply(Subject::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->with(['academicYear', 'schedules.rooms', 'pastSchedules.rooms'])
            ->orderBy('name')
            ->get());

        // これまでの出席（クラスの生徒が受けている授業の出欠を、1つの表にまとめる。AttendanceHistory::classLessonCells()）
        //   出欠の決め方は、授業の詳細の「これまでの出席」・出席率と同じ
        //   表示する週はカレンダーと同じ（月曜〜日曜の、今日までに授業があった日。カレンダーと同じく、古い日から並べる）
        //   ▶（次の週）は今週まで（これからの週には、出欠がまだない）。カレンダーで選べる日も今日まで
        $monday = $calendar['monday'];
        $today = $stats->now()->startOfDay(); // 集計と同じ「今日」
        $historyDays = array_reverse($stats->history()->classLessonDays($class, $monday, $monday->copy()->addDays(6)));
        $historyMaxDate = $calendar['maxDate'] !== null ? min($calendar['maxDate'], $today->toDateString()) : $today->toDateString();

        return view('teacher.analyses.class', [
            'class' => $class,
            // 上の表：学科・担任・出席率
            'departments' => $this->classDepartments($class), // このクラスの生徒の学科（学科の登録順。enrollments_count … その学科の生徒の数）
            'teachers' => $class->teachers()->orderBy('teachers.id')->get(['teachers.id', 'teachers.name']), // 担任（登録の順）
            'overall' => AttendanceStats::rate($records), // このクラスの年度の今日までの、クラス全員・すべての授業の出席率（記録がなければ null）
            // 最初に開くタブ（これまでの出席の週を移ったときは「これまでの出席」、それ以外は「カレンダー」）
            'tab' => $request->query('tab') === 'history' ? 'history' : 'calendar',
            // 授業名の下には、このクラスが受ける教室を出す（LessonPlaces::forClass()）
            'week' => $timetable->build($calendar['monday'], $yearSubjects, $class->id, $places->forClass($class->id)),
            ...$calendar,
            // カレンダーの授業のうち、リンクにする授業（自分が担当している授業だけ。ほかの先生の授業は名前だけ）
            'mySubjectIds' => $this->mySubjectIds($request),
            'students' => $students,
            'months' => $months,
            // 推移：月別の出席率・公欠率・遅刻率・欠席率の折れ線グラフ（年度の12か月。一覧の画面のグラフと同じく、記録がない月は点を打たない）
            'trend' => AttendanceStats::monthlyTrend($records, $class->academicYear === null ? [] : AttendanceStats::yearMonths($class->academicYear)),
            // 生徒ID => 表の1行分
            'studentRows' => $students->mapWithKeys(fn (Student $student) => [
                $student->id => AttendanceStats::row($records->where('student_id', $student->id), $months),
            ])->all(),
            'periodRows' => $this->periodRows($records, $months),
            // これまでの出席（カレンダーと同じ週）
            'history' => $stats->history()->classLessonCells($class, $historyDays), // days（日付・時限・時限ごとの授業名。古い日から）・cells（生徒ID => 「日付|時限」 => 出欠）
            'historyHasNextWeek' => $calendar['hasNextWeek'] && $monday->lt($today->startOfWeek(CarbonInterface::MONDAY)), // ▶ を出すか（今週より前の週だけ）
            'historyMaxDate' => $historyMaxDate, // カレンダーで選べる最後の日（今日。年度が終わっていれば年度の終わり）
        ]);
    }

    // 生徒の詳細：全体の出席率、月別の出欠の内訳の推移（グラフ）と、推移が似ている卒業生・退学生、時限ごと・授業ごとの月別の出席率、毎日の登校時間
    //   担任（今年度、この生徒のクラスを受け持っている）なら、生徒が受けているすべての授業
    //   担当授業の受講生というだけなら、自分の担当授業の分だけ（ほかの先生の授業の出欠は出さない）
    public function showStudent(DateQueryRequest $request, Student $student, AttendanceStats $stats, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places, SimilarLeavers $similar, ArrivalTimes $arrivals): View
    {
        // 今年度の受け持ちクラスの生徒か・担当授業の受講生かは、ルートの ->can('viewAnalysis', 'student')（StudentPolicy）で確かめ済み
        $teacher = $this->currentTeacher($request);
        $year = AcademicYear::currentOrNewest();
        abort_if($year === null, 404);

        $isHomeroom = StudentPolicy::isHomeroomTeacher($teacher, $student, $year->id);
        $enrollment = $student->enrollments()->where('academic_year_id', $year->id)->with('schoolClass.teachers')->first();
        //   途中で受講をやめた授業も、受けていた間の出欠があるので入れる（やめてまた始めた授業は1つにまとめる。新しい期間のほう）
        $subjects = $student->takenSubjects()
            ->where('subjects.academic_year_id', $year->id)
            ->when(! $isHomeroom, fn ($q) => $q->whereHas('teachers', fn ($t) => $t->whereKey($teacher->id)))
            ->with(['schedules.rooms', 'pastSchedules.rooms', 'academicYear']) // academicYear … カレンダーで、授業の期間（前期・後期など）を調べるため。rooms … 教室名
            ->orderBySchedule()
            ->orderByDesc('student_subject.ends_on')
            ->get()
            ->unique('id')
            ->values();
        // 受講をやめた授業（授業ID => 最後の日）。表の授業名に添えて、カレンダーには出さない
        $endedOn = $subjects
            ->mapWithKeys(static fn (Subject $subject): array => [$subject->id => TakingPeriod::of($subject->getRelation('pivot'))[1]])
            ->reject(static fn (string $day): bool => $day === TakingPeriod::NO_END)
            ->all();
        $records = $stats->forSubjects($subjects)->where('student_id', $student->id)->values();

        // 生徒の1週間のカレンダー（出席率と同じ授業：担任ならすべての授業、担任でなければ自分の担当授業だけ）
        //   クラスが決まっていれば、そのクラスが受ける時限だけ（クラスの授業変更でやめた時限は出さない）。未定なら、授業の時限すべて
        $calendar = $this->calendarWeek($request, $year); // 表示する週（今年度のあいだだけ）
        //   授業名の下には、この生徒の教室を出す（生徒ごとに選んだ教室 → なければクラスの教室。LessonPlaces::forStudent()）
        $week = $timetable->build($calendar['monday'], $classMap->apply($subjects->reject(static fn (Subject $subject): bool => isset($endedOn[$subject->id]))->values()), $enrollment?->school_class_id, $places->forStudent($student, $enrollment?->school_class_id));
        $months = AttendanceStats::monthsSoFar($year, $stats->now());

        return view('teacher.analyses.student', [
            'student' => $student,
            'week' => $week,
            ...$calendar,
            // カレンダーの授業のうち、リンクにする授業（自分が担当している授業だけ。ほかの先生の授業は名前だけ）
            'mySubjectIds' => $this->mySubjectIds($request),
            'enrollment' => $enrollment, // 今年度の在籍（在籍していなければ null）
            'ownSubjectsOnly' => ! $isHomeroom, // 自分の担当授業の分だけを出しているか（画面に断り書きを出す）
            'subjects' => $subjects,
            'endedOn' => $endedOn, // 途中で受講をやめた授業の、最後の日
            'months' => $months,
            'overall' => AttendanceStats::rate($records),
            // 推移：月別の出席率・公欠率・遅刻率・欠席率の折れ線グラフ（年度の12か月。クラスの分析と同じく、記録がない月は点を打たない）
            //   数えるのは、上の出席率と同じ授業（担任ならすべての授業、担任でなければ自分の担当授業だけ）
            'trend' => AttendanceStats::monthlyTrend($records, AttendanceStats::yearMonths($year)),
            // 現時点で推移が似ている卒業生・退学生（SimilarLeavers。名前などは入っていない）。担任でなければ null（出さない）
            //   担当授業の分だけの推移と、過去の生徒のすべての授業の推移は、比べられないため
            'similar' => $isHomeroom && $enrollment !== null ? $similar->find($student, $records, $year, $enrollment->grade) : null,
            'nowLabel' => AttendanceStats::yearMonths($year)[$stats->now()->format('Y-m')] ?? null, // グラフに「現時点」の線を引く月（年度と年度のあいだの日なら引かない）
            'periodRows' => $this->periodRows($records, $months),
            // 毎日の登校時間（その日の最初の打刻。ArrivalTimes）。月 => 日ごと。担任でなければ null（出さない）
            //   担当授業の分だけでは、その日の最初の打刻がわからないため
            'arrivals' => $isHomeroom ? $arrivals->forStudent($student, $subjects, $year, $enrollment?->school_class_id, $stats->now()) : null,
            // 授業ID => 表の1行分
            'subjectRows' => $subjects->mapWithKeys(fn (Subject $subject) => [
                $subject->id => AttendanceStats::row($records->where('subject_id', $subject->id), $months),
            ])->all(),
        ]);
    }

    // 授業の詳細：時限ごと・曜日×時限ごと・生徒ごとの出席率
    public function showSubject(Subject $subject, AttendanceStats $stats): View
    {
        // 担当の授業かは、ルートの ->can('view', 'subject')（SubjectPolicy）で確かめ済み
        // 受講生（授業の年度に在籍している生徒だけ。受付・出席一覧と同じ）
        $students = $subject->students()->enrolledIn($subject->academic_year_id)->orderBy('student_number')->get();
        $records = $stats->forSubject($subject);
        $months = AttendanceStats::monthsSoFar($subject->academicYear, $stats->now());

        // 曜日×時限：時限 => [曜日 => 出席率]。曜日は月〜金と、記録がある土日
        $weekdays = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金'];
        foreach ([6 => '土', 7 => '日'] as $day => $label) {
            if ($records->contains('weekday', $day)) {
                $weekdays[$day] = $label;
            }
        }
        $grid = [];
        foreach ($records->groupBy('period')->sortKeys() as $period => $periodRecords) {
            $byDay = AttendanceStats::ratesBy($periodRecords, 'weekday');
            $days = [];
            foreach (array_keys($weekdays) as $day) {
                $days[$day] = $byDay[$day] ?? null; // その曜日のその時限に授業がなければ null
            }
            $grid[$period] = ['days' => $days, 'overall' => AttendanceStats::rate($periodRecords)];
        }

        return view('teacher.analyses.subject', [
            'subject' => $subject,
            'students' => $students,
            'months' => $months,
            'periodRows' => $this->periodRows($records, $months),
            'weekdays' => $weekdays,
            'grid' => $grid,
            // 生徒ID => 表の1行分
            'studentRows' => $students->mapWithKeys(fn (Student $student) => [
                $student->id => AttendanceStats::row($records->where('student_id', $student->id), $months),
            ])->all(),
        ]);
    }

    // 時限ごとの表：時限 => 表の1行分（記録がある時限だけ、時限の順）
    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  array<string, string>  $months
     * @return array<int, array{overall: array{rate: int|null, warning: bool}, months: array<string, array{rate: int|null, warning: bool}>}>
     */
    private function periodRows($records, array $months): array
    {
        return $records->groupBy('period')
            ->sortKeys()
            ->map(fn ($periodRecords) => AttendanceStats::row($periodRecords, $months))
            ->all();
    }

    // クラスの生徒の学科（1つのクラスに、いくつかの学科の生徒がいることもある。管理者のクラスの詳細と同じく、学科の登録順）
    //   enrollments_count … その学科の、このクラスの生徒の数（学科がいくつかあるときに、画面に出す）
    /** @return Collection<int, Department> */
    private function classDepartments(SchoolClass $class): Collection
    {
        return Department::query()
            ->whereHas('enrollments', fn ($query) => $query->where('school_class_id', $class->id))
            ->withCount(['enrollments' => fn (Builder $query) => $query->where('school_class_id', $class->id)])
            ->orderBy('id')
            ->get(['id', 'name']);
    }

    // ログイン中の先生が担当している授業の ID（カレンダーで、授業の詳細へのリンクにする授業）
    /** @return array<int, int> */
    private function mySubjectIds(Request $request): array
    {
        $teacher = $this->currentTeacher($request);

        return $teacher->subjects()->pluck('subjects.id')->map(fn ($id): int => (int) $id)->all();
    }
}
