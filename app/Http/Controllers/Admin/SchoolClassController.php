<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\LessonPlaces;
use App\Services\WeekTimetable;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// クラスの一覧・追加・編集・削除（管理者のみ）
// クラスは年度ごとに別のもの。一覧と追加は ?year=2026 の年度（なければ今年度）、編集はそのクラスの年度で行う
// 過去の年度は読み取り専用（年度の画面で「編集を許可」したときだけ変更できる）
// 受け持ちの教師は「教師」の画面で設定する
class SchoolClassController extends Controller
{
    use SortsList;        // 並び替えの共通処理（$this->applySort() が使えるようになる）
    use UsesAcademicYear; // yearOrFail()・ensureEditable()

    // 生徒数の絞り込みの選択肢（URL の ?students= に使うキー => [画面の文字, 最小, 最大]）
    // 最大が null のものは「〜人以上」。選択肢を増やしたいときは、ここに1行足すだけ
    private const STUDENT_RANGES = [
        '0' => ['label' => '0人', 'min' => 0, 'max' => 0],
        '1-10' => ['label' => '1〜10人', 'min' => 1, 'max' => 10],
        '11-20' => ['label' => '11〜20人', 'min' => 11, 'max' => 20],
        '21-30' => ['label' => '21〜30人', 'min' => 21, 'max' => 30],
        '31-' => ['label' => '31人以上', 'min' => 31, 'max' => null],
    ];

    // 一覧画面（検索・生徒数と受け持ちの教師での絞り込み・並び替え）
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->yearOrFail($request);

        // 検索の文字（空のときや、URL をいじって文字以外が送られてきたときは絞り込まない）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';

        // 空白（全角の空白も）で区切って、キーワードごとに分ける
        // 例：「1年 山田」→ ['1年', '山田']（両方に当てはまるクラスだけを出す）
        $keywords = preg_split('/[\s　]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // 生徒数（STUDENT_RANGES のキーだけ受け付ける。それ以外は「すべて」）
        $students = $request->query('students');
        if (! is_string($students) || ! array_key_exists($students, self::STUDENT_RANGES)) {
            $students = '';
        }

        // 受け持ちの教師：'with'（担任あり）か 'without'（担任なし）。それ以外は「すべて」
        $teachers = $request->query('teachers');
        if (! in_array($teachers, ['with', 'without'], true)) {
            $teachers = '';
        }

        $query = SchoolClass::query()
            ->where('academic_year_id', $year->id) // 選んでいる年度のクラスだけ
            ->with(['classroom', 'teachers' => fn ($q) => $q->orderBy('name')]) // 教室も一緒に読み込む
            ->withCount('students') // 生徒数（$schoolClass->students_count で使える。並び替えにも使う）
            // has()：受け持ちの教師が1人以上いるクラス ／ doesntHave()：1人もいないクラス
            ->when($teachers === 'with', fn ($w) => $w->has('teachers'))
            ->when($teachers === 'without', fn ($w) => $w->doesntHave('teachers'));

        // 生徒数で絞り込む（has('students', '>=', 11) …「生徒が11人以上いるクラス」）
        if ($students !== '') {
            $range = self::STUDENT_RANGES[$students];
            $query->has('students', '>=', $range['min']);
            if ($range['max'] !== null) {
                $query->has('students', '<=', $range['max']);
            }
        }

        // キーワードが、クラス名・受け持ちの教師の名前のどちらかに含まれるクラス
        foreach ($keywords as $keyword) {
            $like = Like::contains($keyword); // 入力の % と _ は、その文字として探す
            $query->where(fn ($w) => $w
                ->whereRaw(Like::sql('name'), [$like])
                ->orWhereHas('teachers', fn ($t) => $t->whereRaw(Like::sql('name'), [$like])));
        }

        // 並び替え（何も指定がなければクラス名の順）
        [$sort, $direction] = $this->applySort($query, $request, $this->sortColumns(), 'name');

        $classes = $query
            ->orderBy('name') // 同じ値どうしはクラス名の順（生徒数が同じクラスなど）
            ->orderBy('id')
            ->paginate(config('app.per_page'))
            ->withQueryString();

        // 何か1つでも絞り込んでいるか（「クリア」の表示や、0件のときの文に使う）
        $filtering = $q !== '' || $students !== '' || $teachers !== '';
        $studentRanges = self::STUDENT_RANGES;

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.classes.partials.list' : 'admin.classes.index';

        return response()
            ->view($view, compact('year', 'classes', 'q', 'students', 'teachers', 'studentRanges', 'filtering', 'sort', 'direction'))
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    public function create(Request $request): View
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);

        return view('admin.classes.form', $this->formData($year, new SchoolClass(['grade' => 1])));
    }

    public function store(Request $request): RedirectResponse
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);

        [$data, $teacherIds] = $this->validated($request, $year);

        $schoolClass = DB::transaction(function () use ($year, $data, $teacherIds): SchoolClass {
            $schoolClass = $year->schoolClasses()->create($data);
            $schoolClass->teachers()->sync($teacherIds); // 担任

            return $schoolClass;
        });

        return redirect()->route('admin.classes.show', [$schoolClass, 'year' => $year->year])
            ->with('status', "「{$schoolClass->name}」を追加しました。");
    }

    // 詳細画面（クラスの生徒と、クラスとして受ける授業の1週間のカレンダー）
    // カレンダーは ?date=2026-11-09 でその日を含む週。省略すると今週（今日がこのクラスの年度でなければ、年度の最初の週）
    public function show(Request $request, SchoolClass $schoolClass, WeekTimetable $timetable, LessonPlaces $places): View
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        // 画面で使う関連を、まとめて読み込む（関連ごとに SQL 1回。ビューで $schoolClass->teachers などと書いても、もう SQL は出ない）
        $schoolClass->load([
            'classroom',    // ホームルームの教室（未設定なら null）
            'academicYear', // 画面の上の「年度更新」へのリンクに使う
            'teachers' => fn ($query) => $query->orderBy('name'), // 受け持ちの教師（0人以上）
        ]);
        $year = $schoolClass->academicYear;

        // クラスの生徒（このクラスの在籍）。出席番号・学科は在籍（年度ごと）にある
        //   並びは出席番号の順（数字として並べる。出席番号が未定の生徒は最後に、名前の順）
        $enrollments = $schoolClass->enrollments()
            ->with([
                'department',
                // 在籍年数：このクラスの年度までに、何年度在籍したか（留年すると学年より多くなる）
                'student' => fn ($query) => $query->withCount(['enrollments as years_count' => fn ($query) => $query
                    ->whereIn('academic_year_id', AcademicYear::query()->where('year', '<=', $year->year)->select('id'))]),
            ])
            ->orderByRaw('enrollments.attend_number is null') // 未定（null）は最後
            ->orderByRaw(Enrollment::ATTEND_NUMBER_AS_NUMBER)
            ->orderBy('id')
            ->get();

        // このクラスの生徒の学科と人数（1つのクラスに、いくつかの学科の生徒がいることもある。学科の登録順）
        $departments = $enrollments->groupBy('department_id')->sortKeys()
            ->map(fn ($group) => ['name' => $group->first()->department->name, 'count' => $group->count()]);

        // 1週間のカレンダーの週（月曜日）
        $today = today();
        $date = match (true) {
            $request->filled('date') => Carbon::parse((string) $request->query('date')),
            $today->between($year->start_date, $year->end_date) => $today,
            default => Carbon::instance($year->start_date), // 年度の最初の日
        };
        $monday = $date->startOfWeek(Carbon::MONDAY);

        // クラスとして受ける授業のカレンダー（教師のホームの「担当クラス」と同じ WeekTimetable で作る）
        //   このクラスの年度の授業を全部渡し、そのうちこのクラスが受ける時限だけを出す
        //   （授業変更で、ふだんは受けない授業に移ってくることもあるので、受講生で先に絞り込まない）
        //   academicYear … 授業の期間（前期・後期など）を調べるため、students.enrollments … どのクラスの授業かを調べるため
        //   （在籍は、この年度の分だけ読み込めばよい。授業の受講生のクラスは、授業の年度の在籍で決まるため）
        $subjects = Subject::query()
            ->where('academic_year_id', $year->id)
            ->with(['academicYear', 'schedules.rooms', 'students.enrollments' => fn ($query) => $query->where('academic_year_id', $year->id)])
            ->orderBy('name')
            ->get();
        // 授業名の下には、このクラスが受ける教室を出す（schedules.rooms … 教室を決める「教室と担当教師」の行）
        ['days' => $days, 'grid' => $grid, 'lastPeriod' => $lastPeriod] = $timetable->build($monday, $subjects, $schoolClass->id, $places->forClass($schoolClass->id));

        return view('admin.classes.show', [
            'schoolClass' => $schoolClass,
            'classroom' => $schoolClass->classroom,
            'academicYear' => $year,
            'teachers' => $schoolClass->teachers,
            'enrollments' => $enrollments,
            'departments' => $departments,
            // 週のカレンダー
            'monday' => $monday,
            'isThisWeek' => $monday->isSameDay($today->copy()->startOfWeek(Carbon::MONDAY)),
            'days' => $days,             // 表示する日（土日は授業があるときだけ）
            'grid' => $grid,             // [時限][日付] の授業
            'lastPeriod' => $lastPeriod, // 最後の時限
            // 前の週・次の週が、このクラスの年度にかかっているか（かかっていなければ、◀・▶ を出さない）
            'hasPrevWeek' => $monday->copy()->subDay()->gte($year->start_date),
            'hasNextWeek' => $monday->copy()->addWeek()->lte($year->end_date),
        ]);
    }
    
    // 編集画面（読み取り専用の年度のクラスなら、見るだけの画面になる）
    public function edit(SchoolClass $schoolClass): View
    {
        return view('admin.classes.form', $this->formData($schoolClass->academicYear, $schoolClass));
    }

    public function update(Request $request, SchoolClass $schoolClass): RedirectResponse
    {
        $year = $schoolClass->academicYear;
        $this->ensureEditable($year);

        [$data, $teacherIds] = $this->validated($request, $year, $schoolClass);

        DB::transaction(function () use ($schoolClass, $data, $teacherIds): void {
            $schoolClass->update($data);
            // 担任（チェックを外した教師は外れる。クラスは1つの年度にしかないので、ほかの年度の受け持ちには影響しない）
            $schoolClass->teachers()->sync($teacherIds);
        });

        return redirect()->route('admin.classes.show', [$schoolClass, 'year' => $year->year])->with('status', '保存しました。');
    }

    public function destroy(SchoolClass $schoolClass): RedirectResponse
    {
        $year = $schoolClass->academicYear;
        $this->ensureEditable($year);

        // 生徒がいるクラスは削除できない（削除すると、生徒のクラスが「未定」に戻ってしまうため）
        if ($schoolClass->students()->exists()) {
            return back()->with('error', "「{$schoolClass->name}」には生徒が所属しているため削除できません。先に生徒のクラスを変更してください。");
        }

        $schoolClass->delete(); // 教師の受け持ち設定は外部キー制約で一緒に削除される

        return redirect()->route('admin.classes.index', ['year' => $year->year])->with('status', '削除しました。');
    }

    // フォーム画面に渡すデータ（年度・クラスと、教室・学年・担任の選択肢）
    /** @return array<string, mixed> */
    private function formData(AcademicYear $year, SchoolClass $schoolClass): array
    {
        // いまの担任（入力エラーで戻ってきたときは、さっき選んでいた教師）
        $selectedTeacherIds = session()->hasOldInput()
            ? array_map('intval', array_filter((array) old('teacher_ids', []), 'is_numeric'))
            : ($schoolClass->exists ? $schoolClass->teachers()->pluck('teachers.id')->map(fn ($id) => (int) $id)->all() : []);

        // 担任の候補：ログインできる教師と、いま担任になっている教師（ログインできなくても、外せるように出す）
        $teachers = Teacher::query()
            ->where(fn ($query) => $query->where('can_login', true)->orWhereIn('id', $selectedTeacherIds))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'login_id', 'can_login']);

        return [
            'year' => $year,
            'schoolClass' => $schoolClass,
            'classrooms' => Classroom::orderBy('floor')->orderBy('name')->get(), // 階 → 教室名の順
            'maxGrade' => Department::maxYears(),
            // いまの担任（画面を開いたときに、下の一覧に並べておく）
            'selectedTeachers' => $teachers->whereIn('id', $selectedTeacherIds)->values(),
            // ---- ここから下は JavaScript に渡す（@json）。担任の欄で、名前・ログインIDで検索する候補 ----
            'teacherOptions' => $teachers->map(fn (Teacher $teacher): array => [
                'id' => $teacher->id,
                'name' => $teacher->name,
                'login_id' => $teacher->login_id,
                'can_login' => $teacher->can_login, // false なら「ログインできない設定」と小さく出す
            ])->values(),
        ];
    }

    // [クラスの項目, 担任の教師IDの配列] を返す
    /** @return array{array<string, mixed>, list<int>} */
    private function validated(Request $request, AcademicYear $year, ?SchoolClass $schoolClass = null): array
    {
        $maxGrade = Department::maxYears();

        $data = $request->validate([
            // 同じ年度の中で、クラス名が重複しないように（年度が違えば同じ名前でもよい）
            'name' => ['required', 'string', 'max:50',
                Rule::unique('school_classes')->where('academic_year_id', $year->id)->ignore($schoolClass)],
            'grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            // ホームルームの教室（「未設定」を選ぶと空 → null で保存される）
            'classroom_id' => ['nullable', 'integer', 'exists:classrooms,id'],
            // 担任（0人でもよい。何人でも）。1つもチェックしなければ送られてこない
            'teacher_ids' => ['nullable', 'array'],
            'teacher_ids.*' => ['integer', 'distinct', 'exists:teachers,id'],
        ], [
            'name.unique' => "{$year->label}には、「:input」というクラスが既にあります。",
        ], [
            'name' => 'クラス名',
            'grade' => '学年',
            'classroom_id' => 'ホームルームの教室',
            'teacher_ids' => '担任',
            'teacher_ids.*' => '担任',
        ]);

        $teacherIds = array_values(array_map('intval', $data['teacher_ids'] ?? []));
        unset($data['teacher_ids']);

        return [$data, $teacherIds];
    }

    // 一覧で並び替えできる列（URL の ?sort= に使うキー => 並び替えに使う列）
    /** @return array<string, mixed> */
    private function sortColumns(): array
    {
        return [
            'name' => 'name',
            'grade' => 'grade',
            'students' => 'students_count', // withCount('students') で作られる「生徒数」の列
        ];
    }
}