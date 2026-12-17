<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ShowsWeekCalendar;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubjectScheduleRoom;
use App\Models\Teacher;
use App\Services\LessonPlaces;
use App\Services\SubjectClassMap;
use App\Services\WeekTimetable;
use App\Support\Like;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 教師の一覧・追加・編集・削除と、受け持ちクラス・担当授業の設定（管理者のみ）
// 教師そのもの（名前・ログインID・ログインできるか）は年度に関係ない
// 受け持ちクラス・担当授業は年度ごとに違うので、?year=2026 の年度（なければ今年度）の分だけを表示・保存する
class TeacherController extends Controller
{
    use ShowsWeekCalendar; // calendarWeek()（カレンダーの表示する週）
    use SortsList; // applySort()
    use UsesAcademicYear; // findYear()（年度がまだ1つもなくても、教師は登録できるようにする）

    // 一覧（検索・担当学年・受け持ちクラス・担当授業での絞り込み・並び替え）
    //   受け持ちクラス・担当授業は、選んでいる年度の分だけで表示・絞り込み・並び替えをする
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->findYear($request); // 受け持ち・担当を表示する年度（年度がまだなければ null）
        abort_if($year === null, 404, '年度が見つかりません。'); // ?year= に、ない年度が指定されたとき
        $yearId = $year->id;

        // 検索の文字（空のときや、URL をいじって文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';

        // 空白（全角の空白も）で区切って、キーワードごとに分ける
        // 例：「山田 数学」→ ['山田', '数学']（両方に当てはまる教師だけを出す）
        $keywords = preg_split('/[\s　]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // 担当学年：範囲の外や数字以外は 0（すべて）
        $maxGrade = Department::maxYears();
        $grade = $request->integer('grade');
        if ($grade < 1 || $grade > $maxGrade) {
            $grade = 0;
        }
        // 受け持ちクラス・担当授業：'none' なら「1つもない教師」。数字ならそのクラス・授業。どちらでもなければ 0（すべて）
        $classId = $request->query('class_id') === 'none' ? 'none' : $request->integer('class_id');
        $subjectId = $request->query('subject_id') === 'none' ? 'none' : $request->integer('subject_id');

        // その年度のクラス・授業だけにする条件（受け持ち・担当の表示・絞り込み・数えるときに使う）
        $inYearClasses = fn ($c) => $c->where('school_classes.academic_year_id', $yearId);
        $inYearSubjects = fn ($s) => $s->where('subjects.academic_year_id', $yearId);

        // リレーションごとに with() を分ける（1つの配列にまとめると、引数がどちらのリレーションか PHPStan が区別できない）
        // 受け持ちクラス・担当授業は、その年度の分だけ
        $query = Teacher::query()
            ->with('schoolClasses', fn ($c) => $inYearClasses($c)->orderBy('name'))
            ->with('subjects', fn ($s) => $inYearSubjects($s)->with('schedules')->orderBySchedule())
            ->withCount(['subjects' => $inYearSubjects]) // その年度の担当授業の数（$teacher->subjects_count。並び替えに使う）
            // 担当学年：その学年のクラスを受け持っている教師（担当授業の学年は見ない）
            ->when($grade > 0, fn ($w) => $w->whereHas('schoolClasses', fn ($c) => $inYearClasses($c)->where('grade', $grade)))
            ->when($classId === 'none', fn ($w) => $w->whereDoesntHave('schoolClasses', $inYearClasses))
            ->when(is_int($classId) && $classId > 0, fn ($w) => $w->whereHas('schoolClasses', fn ($c) => $c->whereKey($classId)))
            ->when($subjectId === 'none', fn ($w) => $w->whereDoesntHave('subjects', $inYearSubjects))
            ->when(is_int($subjectId) && $subjectId > 0, fn ($w) => $w->whereHas('subjects', fn ($s) => $s->whereKey($subjectId)));

        // キーワードが、名前・ログインID・受け持ちクラス名・担当授業名のどれかに含まれる教師
        foreach ($keywords as $keyword) {
            $like = Like::contains($keyword); // 入力の % と _ は、その文字として探す
            $query->where(fn ($w) => $w
                ->whereRaw(Like::sql('name'), [$like])
                ->orWhereRaw(Like::sql('login_id'), [$like])
                ->orWhereHas('schoolClasses', fn ($c) => $inYearClasses($c)->whereRaw(Like::sql('name'), [$like]))
                ->orWhereHas('subjects', fn ($s) => $inYearSubjects($s)->whereRaw(Like::sql('name'), [$like])));
        }

        // 並び替え（何も指定がなければ名前順）
        [$sort, $direction] = $this->applySort($query, $request, $this->sortColumns($yearId), 'name');
        $teachers = $query
            ->orderBy('name')   // 同じ値どうしは名前順
            ->orderBy('id')
            ->paginate(config('app.per_page'))
            ->withQueryString(); // ページ送りのリンクにも、年度・検索・絞り込み・並び順の条件を付ける

        // 何か1つでも絞り込んでいるか（「クリア」の表示と、0件のときの文に使う）
        $filtering = $q !== '' || $grade > 0 || $classId !== 0 || $subjectId !== 0;

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.teachers.partials.list' : 'admin.teachers.index';

        return response()
            ->view($view, [
                'year' => $year,
                'teachers' => $teachers,
                'total' => Teacher::count(), // 検索に関係なく、登録されている教師の人数
                // 絞り込みの選択肢（その年度のクラス・授業だけ）
                'maxGrade' => $maxGrade,
                'classes' => $year->schoolClasses()->orderBy('grade')->orderBy('name')->get(),
                'subjects' => Subject::with('schedules')->where('subjects.academic_year_id', $yearId)->orderBySchedule()->get(),
                ...compact('q', 'grade', 'classId', 'subjectId', 'filtering', 'sort', 'direction'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 一覧で並び替えできる列（URL の ?sort= に使うキー => 並び替えに使う列）
    /** @return array<string, mixed> */
    private function sortColumns(int $yearId): array
    {
        return [
            'name' => 'name',
            'login_id' => 'login_id',
            // 受け持ちクラス：その年度の受け持ちクラスのうち、名前がいちばん前のもの（受け持ちがなければ、昇順で先頭）
            'class' => SchoolClass::selectRaw('min(school_classes.name)')
                ->join('school_class_teacher', 'school_class_teacher.school_class_id', '=', 'school_classes.id')
                ->whereColumn('school_class_teacher.teacher_id', 'teachers.id')
                ->where('school_classes.academic_year_id', $yearId),
            // 担当授業：その年度の担当授業の数（withCount で作った列）
            'subjects' => 'subjects_count',
        ];
    }

    public function create(Request $request): View
    {
        return view('admin.teachers.form', $this->formData($this->findYear($request), new Teacher(['can_login' => true])));
    }

    public function store(Request $request): RedirectResponse
    {
        $year = $this->findYear($request);
        [$data, $classIds, $subjectIds] = $this->validated($request, $year);

        $teacher = DB::transaction(function () use ($year, $data, $classIds, $subjectIds) {
            $teacher = Teacher::create($data);
            $this->syncAssignments($teacher, $year, $classIds, $subjectIds);

            return $teacher;
        });

        return redirect()->route('admin.teachers.show', [$teacher, 'year' => $year?->year])->with('status', "{$teacher->name} 先生を登録しました。");
    }

    // 教師の詳細と、担当授業の1週間のカレンダー（教師のホームの「担当授業」と同じ。?date= でその日の週）
    public function show(Request $request, Teacher $teacher, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places): View
    {
        $calendar = $this->calendarWeek($request); // 表示する週（担当授業は年度をまたぐので、範囲は制限しない）
        $monday = $calendar['monday'];

        // その週にかかる年度（3月末〜4月初めの週は2つ）の担当授業
        //   academicYear … 授業の期間（前期・後期など）を調べるため。授業変更でどのクラスの授業かは、SubjectClassMap で求める
        $weekYearIds = AcademicYear::query()
            ->whereDate('start_date', '<=', $monday->copy()->addDays(6))
            ->whereDate('end_date', '>=', $monday)
            ->pluck('id');
        $subjects = $classMap->apply($teacher->subjects()
            ->whereIn('subjects.academic_year_id', $weekYearIds)
            ->with(['academicYear', 'schedules.rooms'])
            ->orderBy('name')
            ->get());

        return view('admin.teachers.show', [
            'teacher' => $teacher,
            // 授業名の下には、この先生が担当する教室を出す（LessonPlaces::forTeacher()）
            'week' => $timetable->build($monday, $subjects, null, $places->forTeacher($teacher->id)),
            ...$calendar,
        ]);
    }

    public function edit(Request $request, Teacher $teacher): View
    {
        $teacher->load(['schoolClasses', 'subjects']);

        return view('admin.teachers.form', $this->formData($this->findYear($request), $teacher));
    }

    public function update(Request $request, Teacher $teacher): RedirectResponse
    {
        $year = $this->findYear($request);
        [$data, $classIds, $subjectIds] = $this->validated($request, $year, $teacher);

        DB::transaction(function () use ($teacher, $year, $data, $classIds, $subjectIds) {
            $teacher->update($data);
            $this->syncAssignments($teacher, $year, $classIds, $subjectIds);
        });

        return redirect()->route('admin.teachers.show', [$teacher, 'year' => $year?->year])->with('status', '保存しました。');
    }

    public function destroy(Teacher $teacher): RedirectResponse
    {
        // 受け持ち・担当の設定は一緒に削除される。
        // この教師が手動で登録した出席記録は残り、「登録した教師」だけが空になる
        // （過去の受け持ちの記録も消えるので、退職した教師は削除せずに「ログインできる」を外すのがおすすめ）
        $teacher->delete();

        return redirect()->route('admin.teachers.index')->with('status', '削除しました。');
    }

    // 受け持ちクラス・担当授業を、その年度の分だけ入れ替える（ほかの年度の分はそのまま残す）
    // 年度がない、または読み取り専用の年度なら、何も変えない（画面でもチェックボックスを押せなくしている）
    /**
     * @param  array<int, int>  $classIds
     * @param  array<int, int>  $subjectIds
     */
    private function syncAssignments(Teacher $teacher, ?AcademicYear $year, array $classIds, array $subjectIds): void
    {
        if ($year === null || ! $year->isEditable()) {
            return;
        }

        $this->syncInYear($teacher->schoolClasses(), $year->schoolClasses()->pluck('id'), $classIds);
        $this->syncInYear($teacher->subjects(), $year->subjects()->pluck('id'), $subjectIds);

        // 担当から外した授業では、曜日ごとの「教室と担当教師」からも外す（その欄は「未設定」に戻る）
        // （授業の画面では、担当教師に選んだ教師しか選べないので、合わせておく）
        SubjectScheduleRoom::query()
            ->where('teacher_id', $teacher->id)
            ->whereHas('schedule.subject', fn ($q) => $q
                ->where('academic_year_id', $year->id)
                ->whereNotIn('subjects.id', $subjectIds))
            ->update(['teacher_id' => null]);
    }

    // $relation のうち、$yearIds（その年度のクラスや授業）の分だけを $selectedIds に入れ替える
    // （sync() だと、ほかの年度の受け持ちまで外れて、去年の記録が消えてしまう）
    /**
     * @param  BelongsToMany<SchoolClass, Teacher>|BelongsToMany<Subject, Teacher>  $relation
     * @param  Collection<int, int>  $yearIds
     * @param  array<int, int>  $selectedIds
     */
    private function syncInYear(BelongsToMany $relation, Collection $yearIds, array $selectedIds): void
    {
        $relation->detach($yearIds->diff($selectedIds)->values()->all());
        $relation->syncWithoutDetaching($selectedIds);
    }

    /** @return array<string, mixed> */
    private function formData(?AcademicYear $year, Teacher $teacher): array
    {
        // 入力エラーで戻ってきたときは、さっき選んでいたチェック状態を使う
        // （前回の入力は文字列や null のこともあるので、(array) で必ず配列にする）
        $hasOld = session()->hasOldInput();
        $yearId = $year?->id;

        return [
            'year' => $year,
            'teacher' => $teacher,
            // 選べるのは、その年度のクラス・授業だけ
            'classes' => SchoolClass::where('academic_year_id', $yearId)->orderBy('grade')->orderBy('name')->get(),
            'subjects' => Subject::with('schedules')->where('subjects.academic_year_id', $yearId)->orderBySchedule()->get(),
            'selectedClassIds' => array_map('intval', $hasOld
                ? (array) old('class_ids', [])
                : ($teacher->exists ? $teacher->schoolClasses->where('academic_year_id', $yearId)->pluck('id')->all() : [])),
            'selectedSubjectIds' => array_map('intval', $hasOld
                ? (array) old('subject_ids', [])
                : ($teacher->exists ? $teacher->subjects->where('academic_year_id', $yearId)->pluck('id')->all() : [])),
        ];
    }

    // [教師の項目, クラスIDの配列, 授業IDの配列] を返す
    /** @return array{array<string, mixed>, array<int, int>, array<int, int>} */
    private function validated(Request $request, ?AcademicYear $year, ?Teacher $teacher = null): array
    {
        $yearId = $year?->id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'login_id' => [
                'required',
                'string',
                'max:50',
                'regex:/^[a-zA-Z0-9_-]+$/',
                Rule::unique('teachers')->ignore($teacher),
            ],
            // 新規登録では必須。編集では空欄なら今のパスワードのまま
            // 確認欄（password_confirmation）と同じでなければ断る（打ち間違えたまま保存しないように）
            'password' => [$teacher ? 'nullable' : 'required', 'string', 'min:8', 'max:100', 'confirmed'],
            'class_ids' => ['nullable', 'array'],             // 受け持ちクラスは0個でもよい
            // その年度のクラス・授業だけ
            'class_ids.*' => ['integer', 'distinct', Rule::exists('school_classes', 'id')->where('academic_year_id', $yearId)],
            'subject_ids' => ['nullable', 'array'],           // 担当授業も0個でもよい（あとから授業の画面でも設定できる）
            'subject_ids.*' => ['integer', 'distinct', Rule::exists('subjects', 'id')->where('academic_year_id', $yearId)],
        ], [
            'login_id.regex' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください（空白や全角文字は使えません）。',
            'password.confirmed' => 'パスワードと、確認のためのパスワードが一致しません。',
        ], [
            'class_ids.*' => '受け持ちクラス',
            'subject_ids.*' => '担当授業',
        ]);

        $classIds = array_map('intval', $data['class_ids'] ?? []);
        $subjectIds = array_map('intval', $data['subject_ids'] ?? []); // 1つもチェックしていなければ送られてこないので、空の配列にする
        unset($data['class_ids'], $data['subject_ids']);

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        // ログインできるか（チェックを外すと、ログイン中の教師も次の操作でログアウトになる）
        $data['can_login'] = $request->boolean('can_login');

        return [$data, $classIds, $subjectIds];
    }
}