<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\Subject;
use App\Services\AttendanceRecord;
use App\Services\AttendanceStats;
use App\Services\CheckinWindow;
use App\Services\SchoolCalendar;
use Illuminate\Http\Request;
use Illuminate\View\View;

// 担当授業
class SubjectController extends Controller
{

    public function index(): View
{
    
    $subjects = Subject::all();

    return view('teacher.subjects.index', compact('subjects'));
}

    // 授業の詳細（開講時限・学年・受講生徒・クラス・期間・授業数・出席率）
    public function show(Request $request, Subject $subject, SchoolCalendar $calendar, AttendanceStats $stats): View
    {
        $teacher = $request->user('teacher');
        abort_unless($teacher->teachesSubject($subject), 403, 'この授業の担当ではありません。');

        // students.enrollments.schoolClass … 生徒のクラス、academicYear … 期間を調べるため
        $subject->load(['academicYear', 'schedules', 'students.enrollments.schoolClass']);
        $year = $subject->academicYear;

        // クラスごとの受講生徒数（この授業の年度の在籍で数える）。例：['1T1' => 16, '1T2' => 3, '未定' => 1]
        // クラスが決まっていない生徒は「未定」として最後に出す
        $byClass = $subject->students->countBy(fn (Student $student) => $student->enrollmentFor($year)?->schoolClass->name ?? ''); // ?? の左は、途中が null でもエラーにならない
        $classCounts = $byClass->except('')->sortKeys()->all() + ($byClass->has('') ? ['未定' => $byClass->get('')] : []);

        // 期間：開始日・終了日がまだ登録されていなければ、年度の期間（isInTerm と同じ）
        $start = ($subject->start_date ?? $year->start_date)->copy();
        $end = ($subject->end_date ?? $year->end_date)->copy();

        // 授業数（コマ＝時限の数。2時限続く授業は2コマ）
        //   期間の中の日ごとに、祝日・休校・振替・変則授業・授業変更を反映した時限を数える
        $calendar->preload($start, $end); // 日ごとに SQL を出さないように、期間の休校・振替などをまとめて読み込む
        $lessonsTotal = 0;
        $lessonsSoFar = 0; // 今日まで（今日の分を含む）
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $count = count($subject->periodsOn($date));
            $lessonsTotal += $count;
            $lessonsSoFar += $date->lte(today()) ? $count : 0;
        }

        // 出席率（分析の画面と同じ数え方。出欠を取ったコマだけを数える）
        $records = $stats->forSubject($subject);
        $summary = AttendanceStats::summarize($records);

        // 今日この授業があれば、出席を取る時限：受付中か、次に受付が始まる時限（全部終わっていれば最後の時限）
        $todayPeriods = collect($subject->periodsOn(today()));
        $checkinPeriod = $todayPeriods->first(fn (int $period) => ! CheckinWindow::for(today(), $period)->hasClosed(now()))
            ?? $todayPeriods->last();

        return view('teacher.subjects.show', [
            'subject' => $subject,
            'year' => $year,
            'studentsCount' => $subject->students->count(),
            'classCounts' => $classCounts,
            'start' => $start,
            'end' => $end,
            'lessonsTotal' => $lessonsTotal,
            'lessonsSoFar' => $lessonsSoFar,
            'lessonsHeld' => $records->map(fn (AttendanceRecord $record) => "{$record->date}-{$record->period}")->unique()->count(), // 出欠を取ったコマ
            'summary' => $summary, // present・late・excused・absent（のべ人数）と rate（%。数えるコマがなければ null）
            'checkinPeriod' => $checkinPeriod, // 今日この授業がなければ null
        ]);
    }
}