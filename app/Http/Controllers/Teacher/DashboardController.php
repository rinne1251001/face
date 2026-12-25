<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Enums\AttendanceStatus;
use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Concerns\UsesClock;
use App\Http\Controllers\Controller;
use App\Http\Requests\DateQueryRequest;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\LessonPlaces;
use App\Services\SchoolCalendar;
use App\Services\SubjectClassMap;
use App\Services\WeekTimetable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 教師のホーム：担当授業と受け持ちクラスの週のカレンダー・今日の授業・担当授業・受け持ちクラスの一覧
//   朝にすべての先生が開く画面なので、受講生と在籍のモデル（students.enrollments）は読み込まない。
//   授業ごとのクラスは SubjectClassMap（SQL 1本）で求め、受け持ちクラスのカレンダーは、そのクラスに関係する授業だけを読む
class DashboardController extends Controller
{
    use CurrentTeacher; // currentTeacher()（ログイン中の教師）
    use UsesClock; // now()・calendarToday()（いまの時刻は、受付と同じ時計から）

    public function __construct(
        protected readonly ClockInterface $clock, // いまの時刻（テストでは、固定した時計を結びつけられる）
    ) {}

    // ?date=2026-11-24 で、その日を含む週のカレンダー（省略すると今週）
    //   ?date= の形は DateQueryRequest で確かめる
    public function index(DateQueryRequest $request, SchoolCalendar $calendar, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places): View
    {
        $teacher = $this->currentTeacher($request);
        $today = $this->calendarToday();

        $yearId = AcademicYear::currentOrNewest()?->id; // 担当授業・受け持ちクラスは今年度の分だけ出す

        // 今日の授業の「出席 / 受講生」の受講生（授業の年度に在籍している生徒だけ。今日、休学中・退学済みの生徒は数えない）
        //   attendingOn は Student のローカルスコープ（scopeAttendingOn）。withCount の中の Builder は型がわからないので scopes() で呼ぶ
        $countStudents = static function (Builder $students) use ($today): void {
            Subject::enrolledStudentsOnly()($students);
            $students->scopes(['attendingOn' => [$today]]);
        };
        $subjects = $classMap->apply($teacher->subjects()
            ->where('subjects.academic_year_id', $yearId)
            ->with(['academicYear', 'schedules', 'pastSchedules'])
            ->withCount(['students' => $countStudents])
            ->orderBySchedule()
            ->get());

        // 今日の授業を時限ごとの行にする（今日の曜日に時間割がある授業だけ。3〜5限なら3行）
        $todayRows = $subjects
            ->flatMap(fn ($subject) => collect($subject->periodsOn($today))
                ->map(fn ($period) => ['subject' => $subject, 'period' => $period]))
            ->sortBy('period')
            ->values();
        $todaySubjectIds = $todayRows->pluck('subject.id')->unique();

        // 「授業ID-時限」 => 出席＋遅刻の人数
        $presentCounts = Attendance::query()
            ->where('date', $today->toDateString())
            ->whereIn('subject_id', $todaySubjectIds)
            ->whereIn('status', [AttendanceStatus::Present->value, AttendanceStatus::Late->value])
            ->selectRaw('subject_id, period, count(*) as total')
            ->groupBy('subject_id', 'period')
            ->toBase() // 集計した行は Attendance のモデルではないので、素の行（stdClass）として受け取る
            ->get()
            ->mapWithKeys(fn ($row) => ["{$row->subject_id}-{$row->period}" => $row->total]);

        // 確認が必要な打刻（回線が切れていて、あとから届いたもの）：担当授業の、直近 review_days 日の分を「授業 × 日」ごとに数える
        //   attendances_needs_review_index（needs_review, subject_id, date）だけで数えられる
        $reviewDays = max(1, config()->integer('school.checkin.review_days', 7));
        $reviews = $subjects->isEmpty() ? collect() : Attendance::query()
            ->where('needs_review', true)
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->where('date', '>=', $today->copy()->subDays($reviewDays - 1)->toDateString())
            ->where('date', '<=', $today->toDateString())
            ->selectRaw('subject_id, date, count(*) as total')
            ->groupBy('subject_id', 'date')
            ->orderByDesc('date')
            ->orderBy('subject_id')
            ->toBase() // 集計した行は Attendance のモデルではないので、素の行（stdClass）として受け取る
            ->get()
            ->map(fn (object $row): array => [
                'subject' => $subjects->firstWhere('id', (int) $row->subject_id),
                'date' => Carbon::parse((string) $row->date),
                'total' => (int) $row->total,
            ])
            ->filter(fn (array $row): bool => $row['subject'] !== null)
            ->values();

        $classes = $teacher->schoolClasses()
            ->where('school_classes.academic_year_id', $yearId)
            ->withCount('students')
            ->orderBy('name')
            ->get();

        // ===== 週のカレンダー =====
        $monday = Carbon::parse($request->query('date', $today->toDateString()))->startOfWeek(Carbon::MONDAY);
        $sunday = $monday->copy()->addDays(6);

        // その週にかかる年度（3月末〜4月初めの週は2つ）。週を移ると、その年度の授業・クラスで表を作る
        $weekYearIds = AcademicYear::query()
            ->whereDate('start_date', '<=', $sunday)
            ->whereDate('end_date', '>=', $monday)
            ->pluck('id');

        // 担当授業のカレンダー：自分が担当する授業だけ
        //   academicYear … 授業の期間（前期・後期など）を調べるため。授業変更でどのクラスの授業かは、SubjectClassMap で求める
        $mySubjects = $classMap->apply($teacher->subjects()
            ->whereIn('subjects.academic_year_id', $weekYearIds)
            ->with(['academicYear', 'schedules.rooms', 'pastSchedules.rooms']) // rooms … カレンダーの教室名（LessonPlaces）
            ->orderBy('name')
            ->get());

        // 担当クラスのカレンダー：クラスごとに、そのクラスが受ける授業（担当の先生にかかわらず）
        $weekClasses = $teacher->schoolClasses()
            ->whereIn('school_classes.academic_year_id', $weekYearIds)
            ->with('academicYear')
            ->orderBy('academic_year_id')
            ->orderBy('name')
            ->get();
        // 年度の変わり目の週は、去年度と今年度のクラスが並ぶので、クラス名に年度を付ける（例：1T1（2025年度））
        $multiYear = $weekClasses->pluck('academic_year_id')->unique()->count() > 1;
        // 受け持ちクラスに関係する授業だけを読む（年度の全授業は読まない）
        //   ・受け持ちクラスの生徒が受講している授業（SubjectClassMap::subjectIdsTakenBy()。SQL 1本）
        //   ・その週に、クラスの授業変更で「代わりにする」授業
        $classIds = array_values(array_map('intval', $weekClasses->modelKeys()));
        $relatedSubjectIds = $classIds === [] ? [] : array_values(array_unique([
            ...$classMap->subjectIdsTakenBy($classIds),
            ...ClassLessonChange::query()
                ->whereIn('school_class_id', $classIds)
                ->whereBetween('date', [$monday->toDateString(), $sunday->toDateString()])
                ->whereNotNull('to_subject_id')
                ->pluck('to_subject_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
        ]));
        $yearSubjects = $relatedSubjectIds === []
            ? collect()
            : $classMap->apply(Subject::query()
                ->whereKey($relatedSubjectIds)
                ->whereIn('academic_year_id', $weekClasses->pluck('academic_year_id')->unique())
                ->with(['academicYear', 'schedules.rooms', 'pastSchedules.rooms']) // rooms … カレンダーの教室名（LessonPlaces）
                ->orderBy('name')
                ->get());
        $classWeeks = $weekClasses->map(fn (SchoolClass $schoolClass) => [
            'schoolClass' => $schoolClass,
            'label' => $multiYear ? "{$schoolClass->name}（{$schoolClass->academicYear->label}）" : $schoolClass->name,
            'week' => $timetable->build(
                $monday,
                $yearSubjects->where('academic_year_id', $schoolClass->academic_year_id)->values(),
                $schoolClass->id,
                $places->forClass($schoolClass->id), // 授業名の下に、このクラスが受ける教室
            ),
        ]);

        return view('teacher.dashboard', [
            'today' => $today,
            'todayLabel' => Subject::DAYS[$today->dayOfWeekIso],
            'todayNote' => $calendar->dayNote($today),
            'todayRows' => $todayRows,
            'presentCounts' => $presentCounts,
            'subjects' => $subjects,
            'classes' => $classes,
            'reviews' => $reviews,        // 確認が必要な打刻（[subject, date, total] の一覧。新しい日から）
            'reviewDays' => $reviewDays,
            // 週のカレンダー
            'monday' => $monday,
            'isThisWeek' => $monday->isSameDay($today->copy()->startOfWeek(Carbon::MONDAY)),
            // days・grid・lastPeriod。授業名の下に、自分が担当する教室（LessonPlaces::forTeacher()）
            'subjectWeek' => $timetable->build($monday, $mySubjects, null, $places->forTeacher($teacher->id)),
            'classWeeks' => $classWeeks,                              // クラスごとの [schoolClass, label, week]
            // 週のカレンダーで、授業の詳細へのリンクにする授業（自分が担当する授業だけ。ほかの先生の授業の詳細は開けないため）
            'mySubjectIds' => $mySubjects->modelKeys(),
        ]);
    }
}
