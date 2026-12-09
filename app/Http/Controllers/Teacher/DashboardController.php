<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\SchoolCalendar;
use App\Services\WeekTimetable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

// 教師のホーム：担当授業と受け持ちクラスの週のカレンダー・今日の授業・担当授業・受け持ちクラスの一覧
class DashboardController extends Controller
{
    // ?date=2026-11-24 で、その日を含む週のカレンダー（省略すると今週）
    public function index(Request $request, SchoolCalendar $calendar, WeekTimetable $timetable): View
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        $teacher = $request->user('teacher');
        $today = today();

        $yearId = AcademicYear::currentOrNewest()?->id; // 担当授業・受け持ちクラスは今年度の分だけ出す

        $subjects = $teacher->subjects()
            ->where('subjects.academic_year_id', $yearId)
            ->with(['academicYear', 'schedules'])
            ->withCount('students')
            ->orderBySchedule()
            ->get();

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
            ->whereIn('status', ['present', 'late'])
            ->selectRaw('subject_id, period, count(*) as total')
            ->groupBy('subject_id', 'period')
            ->toBase() // 集計した行は Attendance のモデルではないので、素の行（stdClass）として受け取る
            ->get()
            ->mapWithKeys(fn ($row) => ["{$row->subject_id}-{$row->period}" => $row->total]);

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
        $mySubjects = $teacher->subjects()
            ->whereIn('subjects.academic_year_id', $weekYearIds)
            // academicYear … 授業の期間（前期・後期など）を調べるため、students.enrollments … 授業変更でどのクラスの授業かを調べるため
            ->with(['academicYear', 'schedules', 'students.enrollments'])
            ->orderBy('name')
            ->get();

        // 担当クラスのカレンダー：クラスごとに、そのクラスが受ける授業（担当の先生にかかわらず、すべて）
        $weekClasses = $teacher->schoolClasses()
            ->whereIn('school_classes.academic_year_id', $weekYearIds)
            ->with('academicYear')
            ->orderBy('academic_year_id')
            ->orderBy('name')
            ->get();
        // 年度の変わり目の週は、去年度と今年度のクラスが並ぶので、クラス名に年度を付ける（例：1T1（2025年度））
        $multiYear = $weekClasses->pluck('academic_year_id')->unique()->count() > 1;
        $yearSubjects = $weekClasses->isEmpty()
            ? collect()
            : Subject::query()
                ->whereIn('academic_year_id', $weekClasses->pluck('academic_year_id')->unique())
                ->with(['academicYear', 'schedules', 'students.enrollments'])
                ->orderBy('name')
                ->get();
        $classWeeks = $weekClasses->map(fn (SchoolClass $schoolClass) => [
            'schoolClass' => $schoolClass,
            'label' => $multiYear ? "{$schoolClass->name}（{$schoolClass->academicYear->label}）" : $schoolClass->name,
            'week' => $timetable->build(
                $monday,
                $yearSubjects->where('academic_year_id', $schoolClass->academic_year_id)->values(),
                $schoolClass->id,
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
            // 週のカレンダー
            'monday' => $monday,
            'isThisWeek' => $monday->isSameDay($today->copy()->startOfWeek(Carbon::MONDAY)),
            'subjectWeek' => $timetable->build($monday, $mySubjects), // days・grid・lastPeriod
            'classWeeks' => $classWeeks,                              // クラスごとの [schoolClass, label, week]
            // 週のカレンダーで、授業の詳細へのリンクにする授業（自分が担当する授業だけ。ほかの先生の授業の詳細は開けないため）
            'mySubjectIds' => $mySubjects->modelKeys(),
        ]);
    }
}