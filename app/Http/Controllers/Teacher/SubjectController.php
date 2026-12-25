<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\SubjectScheduleRoom;
use App\Queries\Concerns\FiltersSubjects;
use App\Services\AttendanceStats;
use App\Services\CheckinWindow;
use App\Services\SchoolCalendar;
use App\Services\TakingPeriod;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

// 担当授業
class SubjectController extends Controller
{
    // 授業の詳細の「これまでの出席」で、1ページに出す日数（新しい日から）
    private const HISTORY_DAYS_PER_PAGE = 30;

    use CurrentTeacher; // currentTeacher()（ログイン中の教師）
    use FiltersSubjects; // 期間・時限・受講生徒数での絞り込み（管理者の授業一覧と共通）
    use SortsList; // applySort()
    use UsesAcademicYear; // findYear()

    // 担当授業の一覧（今年度。?year=2026 があればその年度）
    //   検索（授業名・クラス名）・期間・時限・教室・生徒数での絞り込みと、並び替えができる（何も指定がなければ時間割の順）
    //   教室は、授業の曜日ごとに登録した教室（同じ授業でも、曜日やクラスで教室が違うことがある）
    public function index(Request $request): Response
    {
        $teacher = $this->currentTeacher($request);
        $year = $this->findYear($request); // 年度が1つもなければ null（授業も0件）

        // この教師が担当している、この年度の授業（絞り込みの選択肢と、一覧の元）
        $mine = fn (): Builder => Subject::query()
            ->where('subjects.academic_year_id', $year->id ?? 0)
            ->whereHas('teachers', fn ($t) => $t->whereKey($teacher->id));

        // 検索の文字（文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';
        // 期間：担当授業にある期間だけ受け付ける。時限・生徒数：範囲の外や、おかしな値なら「すべて」
        $terms = $this->termOptions($mine());
        $term = $this->termChoice($request, $terms);
        $period = $this->periodChoice($request);
        $students = $this->studentsChoice($request);
        // 教室：担当授業で使う教室だけ受け付ける（選択肢。教室名の順）
        $classrooms = Classroom::query()
            ->whereIn('id', SubjectScheduleRoom::query()
                ->whereHas('schedule', fn ($s) => $s->where('ends_on', TakingPeriod::NO_END)->whereIn('subject_id', $mine()->select('subjects.id'))) // いまの時間割
                ->whereNotNull('classroom_id')
                ->select('classroom_id'))
            ->orderBy('name')
            ->get(['id', 'name']);
        $classroomId = $request->integer('classroom_id');
        if (! $classrooms->contains('id', $classroomId)) {
            $classroomId = 0;
        }

        $query = $mine()
            ->with(['schedules.rooms.classroom', 'schoolClasses' => fn ($c) => $c->orderBy('name')])
            ->withCount(['students' => Subject::enrolledStudentsOnly()]) // 受講生徒数（授業の年度に在籍している生徒だけ。並び替えにも使う）
            // キーワード：授業名・クラス名
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w
                ->whereRaw(Like::sql('subjects.name'), [Like::contains($q)])
                ->orWhereHas('schoolClasses', fn ($c) => $c->whereRaw(Like::sql('name'), [Like::contains($q)]))))
            ->when($term !== '', fn ($w) => $this->whereTerm($w, $term))
            ->when($period > 0, fn ($w) => $this->wherePeriod($w, $period))
            ->when($classroomId > 0, fn ($w) => $w->whereHas('schedules.rooms', fn ($r) => $r->where('classroom_id', $classroomId)))
            ->when($students !== '', fn ($w) => $this->whereStudentCount($w, $students));

        // 並び替え（何も指定がなければ時間割の順）
        [$sort, $direction] = $this->applySort($query, $request, [
            'name' => 'subjects.name',
            // 期間：開始日の順（通年の授業は開始日が空なので、昇順では先頭、降順では最後になる）
            'term' => 'subjects.start_date',
            // 時限：いちばん早い曜日・時限の順（月曜1限 → 100＋1 = 101）
            'schedule' => SubjectSchedule::selectRaw('min(day_of_week * 100 + period_start)')
                ->whereColumn('subject_schedules.subject_id', 'subjects.id')
                ->where('subject_schedules.ends_on', TakingPeriod::NO_END),
            // 教室：名前がいちばん前の教室の順（教室が登録されていない授業は、昇順で先頭）
            'classroom' => Classroom::selectRaw('min(classrooms.name)')
                ->join('subject_schedule_rooms', 'subject_schedule_rooms.classroom_id', '=', 'classrooms.id')
                ->join('subject_schedules', 'subject_schedules.id', '=', 'subject_schedule_rooms.subject_schedule_id')
                ->whereColumn('subject_schedules.subject_id', 'subjects.id')
                ->where('subject_schedules.ends_on', TakingPeriod::NO_END),
            'students' => 'students_count', // withCount('students') で作られる「受講生徒数」の列
        ], 'schedule');

        $subjects = $query
            ->orderBySchedule() // 同じ値どうしは時間割の順 → 授業名の順
            ->orderBy('subjects.id')
            ->get();

        // 何か1つでも絞り込んでいるか（「クリア」の表示と、0件のときの文に使う）
        $filtering = $q !== '' || $term !== '' || $period > 0 || $classroomId > 0 || $students !== '';

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'teacher.subjects.partials.list' : 'teacher.subjects.index';

        return response()
            ->view($view, [
                'year' => $year,
                'subjects' => $subjects,
                // 絞り込みの選択肢
                'terms' => $terms,                         // 期間（キー => 「4月1日 - 9月30日」「通年」）
                'maxPeriod' => Subject::maxPeriod(),       // 時限（1〜最後の時限）
                'classrooms' => $classrooms,               // 教室（担当授業で使う教室だけ）
                'studentRanges' => self::STUDENT_RANGES,   // 受講生徒数
                ...compact('q', 'term', 'period', 'classroomId', 'students', 'filtering', 'sort', 'direction'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 授業の詳細（開講時限・学年・受講生徒・クラス・期間・授業数・出席率・これまでの出席）
    //   判定に使う「いま」は、出席率の集計（AttendanceStats）と同じものを1回だけ取って使う（$stats->now()）
    //   今日までの授業数・出席を取る時限・出席率の「受付が終わったコマか」が、同じ時刻で決まる
    //   これまでの出席は、新しい日から HISTORY_DAYS_PER_PAGE 日ずつ（?page=2 で、その前の日）
    public function show(Request $request, Subject $subject, SchoolCalendar $calendar, AttendanceStats $stats): View
    {
        // 担当の授業かは、ルートの ->can('view', 'subject')（SubjectPolicy）で確かめ済み
        $now = $stats->now(); // このリクエストの「今」は1回だけ取る
        $today = $now->startOfDay();
        // students … 受講生（授業の年度に在籍している生徒だけ。受付・出席一覧と同じ）。enrollments.schoolClass … 生徒のクラス
        // academicYear … 期間を調べるため
        $subject->load([
            'academicYear',
            'schedules',
            'pastSchedules', // 年度の途中で時間割を変えていたら、授業数・これまでの出席は、その日の時間割で数える
            'students' => fn ($students) => $students->enrolledIn($subject->academic_year_id)->with('enrollments.schoolClass'),
        ]);
        $year = $subject->academicYear ?? abort(404); // 授業には必ず年度がある（外部キー）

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
            $lessonsSoFar += $date->lte($today) ? $count : 0;
        }

        // 出席率（分析の画面と同じ数え方。出欠を取ったコマだけを数える）
        $records = $stats->forSubject($subject);
        $summary = AttendanceStats::summarize($records);

        // これまでの出席（生徒 × 授業があった日の時限）。出欠の決め方は、出席率の数え方と同じ（AttendanceHistory::lessonCells()）
        //   ページの番号が範囲の外や、おかしな値なら、いちばん近いページ
        //   ページ送りは、ほかの一覧と同じ partials.pagination で出せるように、日の一覧を LengthAwarePaginator にする
        //   （押したあとは、表のところ（#history）から見えるように）
        $lessonDays = $stats->history()->lessonDays($subject);
        $lastPage = max(1, (int) ceil(count($lessonDays) / self::HISTORY_DAYS_PER_PAGE));
        $page = min(max(1, $request->integer('page', 1)), $lastPage);
        $pageDays = array_slice($lessonDays, ($page - 1) * self::HISTORY_DAYS_PER_PAGE, self::HISTORY_DAYS_PER_PAGE);
        $historyPages = (new LengthAwarePaginator($pageDays, count($lessonDays), self::HISTORY_DAYS_PER_PAGE, $page, [
            'path' => $request->url(),
            'pageName' => 'page',
        ]))->fragment('history');
        $history = $stats->history()->lessonCells($subject, $pageDays);

        // 今日この授業があれば、出席を取る時限：受付中か、次に受付が始まる時限（全部終わっていれば最後の時限）
        $todayPeriods = collect($subject->periodsOn($today));
        $checkinPeriod = $todayPeriods->first(fn (int $period) => ! CheckinWindow::for($today, $period)->hasClosed($now))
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
            'lessonsHeld' => $stats->lessonsHeld($subject), // 出欠を取ったコマ（記録が1件以上あるコマ）
            'summary' => $summary, // present・late・excused・absent（のべ人数）と rate（%。数えるコマがなければ null）
            'checkinPeriod' => $checkinPeriod, // 今日この授業がなければ null
            // これまでの出席
            'historyStudents' => $this->studentsInTableOrder($subject->students, $year),
            'history' => $history, // days（日付と時限。新しい日から）・cells（生徒ID => 「日付|時限」 => 出欠）
            'historyPages' => $historyPages, // ページ送り（partials.pagination に渡す。1ページに HISTORY_DAYS_PER_PAGE 日）
        ]);
    }

    // 表の順（クラス名の順 → 学籍番号の順。クラスが未定の生徒は最後）。出席一覧の表と同じ並び
    /**
     * @param  EloquentCollection<int, Student>  $students
     * @return EloquentCollection<int, Student>
     */
    private function studentsInTableOrder(EloquentCollection $students, ?AcademicYear $year): EloquentCollection
    {
        return $students
            ->sortBy(fn (Student $student) => [
                ($year !== null ? $student->enrollmentFor($year)?->schoolClass?->name : null) ?? "\u{FFFF}", // クラスが未定なら最後
                $student->student_number,
            ])
            ->values();
    }
}
