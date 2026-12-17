<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Roster\SyncStudentSubjects;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Services\Face\FaceImageStore;
use App\Services\Face\FaceIndexVersion;
use App\Services\Face\FaceQuality;
use App\Services\SubjectClassMap;
use App\Services\LessonPlaces;
use App\Services\WeekTimetable;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 生徒の一覧・追加・編集・削除（管理者のみ）
// クラス・出席番号・学年・受講する授業は年度ごとに違うので、どの画面も「どの年度か」を ?year=2026 で受け取る
//   （フォームでは hidden の year。指定がなければ今年度）
// 過去の年度は読み取り専用。年度の画面で「編集を許可」したときだけ変更できる
// 受講する授業と、授業ごとの教室の保存は SyncStudentSubjects（App\Actions\Roster）
class StudentController extends Controller
{
    use SortsList, UsesAcademicYear;

    // 顔写真での絞り込み（URL の ?faces= の値 => 選択肢の名前）
    //   good・fair・poor は登録品質（顔写真の一覧と同じ判定。FaceQuality::of()）
    private const FACE_FILTERS = [
        'registered' => '登録済',
        'unregistered' => '未登録',
        'good' => '良い',
        'fair' => 'ふつう',
        'poor' => '要再登録',
    ];

    // 一括登録で、1回の INSERT に入れる行数（1回の SQL が長くなりすぎないように）
    private const BULK_CHUNK = 500;

    public function __construct(
        private FaceQuality $faceQuality,
        private SyncStudentSubjects $syncSubjects, // 受講する授業と、授業ごとの教室（この年度の分だけ入れ替える）
        private ClockInterface $clock,             // いまの時刻（一覧の「今日」・一括登録の作成日時。テストでは固定した時計を結びつけられる）
    ) {}

    // 一覧：選んだ年度に在籍している生徒だけを出す（卒業生は、過去の年度を選ぶと見える）
    // 検索・学科・学年・クラス・顔写真での絞り込み・並び替え
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }

        $year = $this->yearOrFail($request);

        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';
        // 学科・学年：選んでいなければ 0（すべて）。URL をいじって数字以外が送られてきたときも 0
        $departmentId = $request->integer('department_id');
        $maxGrade = Department::maxYears();
        $grade = $request->integer('grade');
        if ($grade < 1 || $grade > $maxGrade) {
            $grade = 0;
        }
        // クラス：'none' ならクラス未定の生徒だけ。数字ならそのクラス。どちらでもなければ 0（すべて）
        $classId = $request->query('class_id') === 'none' ? 'none' : $request->integer('class_id');
        // 顔写真：FACE_FILTERS のキーだけ受け付ける。それ以外は「すべて」
        $faces = $request->query('faces');
        if (! is_string($faces) || ! array_key_exists($faces, self::FACE_FILTERS)) {
            $faces = '';
        }

        $today = CarbonImmutable::instance($this->clock->now())->startOfDay(); // このリクエストの「今日」は1回だけ取る（ClockInterface）

        $query = Student::query()
            // その年度の在籍（クラス・出席番号）も一緒に読み込む。ビューでは $student->enrollmentFor($year) で使う
            ->with(['enrollments' => fn ($e) => $e->where('academic_year_id', $year->id)->with('schoolClass')])
            // 今日にかかっている休学・退学（状態の列に「休学中」「退学」と出す）
            ->with(['leaves' => fn ($leave) => $leave->covering($today)])
            ->withCount('faceSamples')
            // その年度に在籍している生徒だけ
            // 学科・学年・クラスは年度ごとの在籍に記録しているので、その年度の在籍で絞り込む
            ->whereHas('enrollments', fn ($e) => $e
                ->where('academic_year_id', $year->id)
                ->when($departmentId > 0, fn ($e) => $e->where('department_id', $departmentId))
                ->when($grade > 0, fn ($e) => $e->where('grade', $grade))
                ->when($classId === 'none', fn ($e) => $e->whereNull('school_class_id'))
                ->when(is_int($classId) && $classId > 0, fn ($e) => $e->where('school_class_id', $classId)))
            // キーワード（空なら絞り込まない：名前・フリガナ・学籍番号・出席番号・クラス名）
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->whereRaw(Like::sql('name'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('furigana'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('student_number'), [Like::contains($q)])
                // 出席番号とクラス名は、その年度の在籍で探す
                ->orWhereHas('enrollments', fn ($e) => $e
                    ->where('academic_year_id', $year->id)
                    ->where(fn ($e) => $e
                        ->whereRaw(Like::sql('attend_number'), [Like::contains($q)])
                        ->orWhereHas('schoolClass', fn ($c) => $c->whereRaw(Like::sql('name'), [Like::contains($q)]))))))
            // 顔写真（登録済・未登録）
            ->when($faces === 'registered', fn ($query) => $query->has('faceSamples'))
            ->when($faces === 'unregistered', fn ($query) => $query->doesntHave('faceSamples'));

        // 顔写真の登録品質（良い・ふつう・要再登録）。ほかの条件で絞り込んだあとに判定する
        if (in_array($faces, ['good', 'fair', 'poor'], true)) {
            $this->whereFaceQuality($query, $faces);
        }

        // 並び替え（何も指定がなければクラス順）
        [$sort, $direction] = $this->applySort($query, $request, $this->sortColumns($year), 'class');

        $students = $query
            ->orderBy('student_number') // 同じ値どうしは学籍番号順（同じクラスの中など）
            ->orderBy('id')
            ->paginate(config('app.per_page'))
            ->withQueryString();       // ページ送りのリンクにも、年度・検索・並び替えの条件を付ける

        // 何か1つでも絞り込んでいるか（「クリア」の表示に使う）
        $filtering = $q !== '' || $departmentId > 0 || $grade > 0 || $classId !== 0 || $faces !== '';

        // Ajax（並び替え・ページ送り）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.students.partials.list' : 'admin.students.index';

        return response()
            ->view($view, [
                'year' => $year,
                'years' => AcademicYear::query()->orderByDesc('year')->get(), // 年度の切り替えの選択肢
                'departments' => Department::orderBy('id')->get(),             // 学科の絞り込みの選択肢
                'maxGrade' => $maxGrade,                                       // 学年の絞り込みの選択肢（1〜いちばん長い学科の年数）
                'classes' => $this->classesOf($year),                          // クラスの絞り込みの選択肢（その年度のクラスだけ）
                'faceFilters' => self::FACE_FILTERS,                            // 顔写真の絞り込みの選択肢
                ...compact('students', 'q', 'departmentId', 'grade', 'classId', 'faces', 'filtering', 'sort', 'direction'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 顔写真の登録品質（good・fair・poor）で絞り込む
    //   登録品質は、写真どうしの似ている度合いを PHP で計算して決める（顔写真の一覧と同じ判定）ので、SQL だけでは絞り込めない
    //   そこで、ほかの条件で絞り込んだ生徒の登録品質を FaceQuality に聞いて（結果は写真が変わるまでキャッシュされる）、
    //   当てはまった生徒の ID で絞り込む（並び替え・ページ送りは、そのあとにふつうにできる）
    /** @param  Builder<Student>  $query */
    private function whereFaceQuality(Builder $query, string $level): void
    {
        // 生徒ID => good／fair／poor（今のモデルの写真が2枚以上ある生徒だけ）
        // select で生徒の ID だけにする（withCount の写真の枚数の列などは付けない）
        $levels = $this->faceQuality->levels((clone $query)->select('students.id'));

        $query->whereIn('students.id', array_keys($levels, $level, true)); // 1人もいなければ、0件になる
    }

    // 一覧で並び替えできる列（URL の ?sort= に使うキー => 並び替えに使う列）
    // 並び替えを増やすときは、ここに1行足して、ビューの見出しを partials.sort-header にするだけ
    /** @return array<string, mixed> */
    private function sortColumns(AcademicYear $year): array
    {
        return [
            'student_number' => 'student_number',
            'name'           => 'furigana',
            // 出席番号とクラス名は別のテーブル（その年度の在籍）にあるので、サブクエリで取り出して並び替える
            // 出席番号は文字列なので、数値に変換してから並べる（9 → 11 の順になるように）
            'attend_number'  => Enrollment::selectRaw(Enrollment::ATTEND_NUMBER_AS_NUMBER)
                ->whereColumn('enrollments.student_id', 'students.id')
                ->where('enrollments.academic_year_id', $year->id),
            'class'          => SchoolClass::select('school_classes.name')
                ->join('enrollments', 'enrollments.school_class_id', '=', 'school_classes.id')
                ->whereColumn('enrollments.student_id', 'students.id')
                ->where('enrollments.academic_year_id', $year->id),
        ];
    }

    public function create(Request $request): View
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);

        return view('admin.students.form', $this->formData($year, new Student(['is_active' => true]), new Enrollment(['grade' => 1])));
    }

    public function store(Request $request): RedirectResponse
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);
        [$studentData, $enrollmentData, $subjectIds, $subjectRooms] = $this->validated($request, $year);

        $student = DB::transaction(function () use ($year, $studentData, $enrollmentData, $subjectIds, $subjectRooms) {
            $student = Student::create($studentData);
            $student->enrollments()->create($enrollmentData + ['academic_year_id' => $year->id]);
            $this->syncSubjects->handle($student, $year, $subjectIds, $subjectRooms);

            return $student;
        });

        // 「保存して顔写真を登録する」ボタンなら顔の登録画面へ、「保存のみ」なら一覧へ
        if ($request->input('next') === 'faces') {
            return redirect()->route('admin.faces.create', $student)
                ->with('status', '生徒を登録しました。続けて顔写真を登録してください。');
        }

        return redirect()->route('admin.students.show', [$student, 'year' => $year->year])
            ->with('status', "{$student->name} さんを登録しました。顔写真は一覧の「顔を登録」から後で登録できます。");
    }


    public function show(Request $request, Student $student, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places): View
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]); // カレンダーで表示する週（その日を含む週）

        // 画面で使う関連を、まとめて読み込む（関連ごとに SQL 1回。在籍が何年分あっても SQL は増えない）
        //   年度は生徒ではなく在籍（enrollments）ごとにある。在籍と一緒に、年度・クラス・クラス担任も読み込む
        $student->load([
            'enrollments' => fn ($query) => $query->with([
                'academicYear',
                'department', // 学科は年度ごと（転科した生徒は、年度によって違う）
                'schoolClass.teachers' => fn ($query) => $query->orderBy('name'), // クラス担任（名前順）
            ]),
            // 休学・退学（初日の順）
            'leaves' => fn ($query) => $query->orderBy('start_date')->orderBy('id'),
            // 顔写真（画像があるものだけ）。特徴量（embedding）は大きいので読み込まない
            'faceSamples' => fn ($query) => $query
                ->select(['id', 'student_id', 'image_path', 'model_version', 'created_at'])
                ->whereNotNull('image_path')
                ->orderBy('id'),
        ]);

        // 在籍の履歴（新しい年度が上）
        $enrollments = $student->enrollments->sortByDesc(fn (Enrollment $enrollment) => $enrollment->academicYear->year)->values();

        // ?year= の年度（なければ今年度）の在籍。その年度にいなければ、いちばん新しい年度の在籍（1つもなければ null）
        $year = $this->findYear($request);
        $enrollment = ($year ? $student->enrollmentFor($year) : null) ?? $enrollments->first();

        return view('admin.students.show', [
            'student' => $student,
            'enrollment' => $enrollment,
            'academicYear' => $enrollment?->academicYear, // 表示している在籍の年度
            'enrollments' => $enrollments,
            'faceSamples' => $student->faceSamples,
            // 受講している授業の1週間のカレンダー（在籍が1つもなければ出さないので、week は null）
        ] + ($enrollment !== null
            ? $this->weekCalendar($request, $student, $enrollment, $timetable, $classMap, $places)
            : ['week' => null]));
    }

    // 生徒が受講している授業の1週間のカレンダー（クラスの詳細のカレンダーと同じ WeekTimetable で作る）
    //   表示している在籍の年度の、受講している授業だけを出す（出席を取るときの「受けるはずの生徒」と同じ考え方）
    //   クラスが決まっていれば、そのクラスが受ける時限だけ（クラスの授業変更でやめた時限は出さない）。未定なら、授業の時限すべて
    //   祝日・休校・振替・変則授業も反映する
    /** @return array<string, mixed> */
    private function weekCalendar(Request $request, Student $student, Enrollment $enrollment, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places): array
    {
        $year = $enrollment->academicYear;

        // 表示する週（月曜日）。指定がなければ、年度の途中なら今週、年度の外なら年度の最初の週
        $today = today();
        $date = match (true) {
            $request->filled('date') => Carbon::parse((string) $request->query('date')),
            $today->between($year->start_date, $year->end_date) => $today,
            default => Carbon::instance($year->start_date),
        };
        $monday = $date->startOfWeek(Carbon::MONDAY);

        // academicYear … 授業の期間（前期・後期など）を調べるため
        // どのクラスの授業か（授業変更の反映に使う）は、SubjectClassMap で SQL 1本で求める（受講生と在籍を読み込まない）
        $subjects = $classMap->apply($student->subjects()
            ->where('subjects.academic_year_id', $year->id)
            ->with(['academicYear', 'schedules.rooms'])
            ->orderBy('name')
            ->get());

        return [
            // 授業名の下には、この生徒の教室を出す（生徒ごとに選んだ教室 → なければクラスの教室。LessonPlaces::forStudent()）
            'week' => $timetable->build($monday, $subjects, $enrollment->school_class_id, $places->forStudent($student, $enrollment->school_class_id)),
            'hasSubjects' => $subjects->isNotEmpty(), // false なら「受講している授業はありません」と出す
            'monday' => $monday,
            'isThisWeek' => $monday->isSameDay($today->copy()->startOfWeek(Carbon::MONDAY)),
            // 前の週・次の週が、この年度にかかっているか（かかっていなければ、◀・▶ を出さない）
            'hasPrevWeek' => $monday->copy()->subDay()->gte($year->start_date),
            'hasNextWeek' => $monday->copy()->addWeek()->lte($year->end_date),
        ];
    }

    // 一斉追加の画面
    public function bulkCreate(Request $request): View
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);

        $subjects = $this->subjectsOf($year);

        return view('admin.students.bulk', [
            'year'               => $year,
            'departments'        => Department::orderBy('id')->get(),
            'maxGrade'           => Department::maxYears(),
            'classes'            => $this->classesOf($year),
            'subjects'           => $subjects,
            'subjectOptions'     => $this->subjectOptions($subjects), // 受講する授業の検索の候補
            // 受講する授業の表に最初から出す授業：入力エラーで戻ってきたときは、さっきチェックしていた授業（最初は空）
            //   前回の入力は文字列や null のこともあるので、必ず配列にする
            'selectedSubjectIds' => array_map('intval', (array) old('subject_ids', [])),
        ]);
    }

    // 一斉追加の保存（1人でもエラーがあれば、誰も登録しない）
    // 学科と学年は全員共通。クラスと出席番号は、行ごとに入れても空（未定）のままでもよい
    public function bulkStore(Request $request, FaceIndexVersion $faceVersion): RedirectResponse
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);

        // 名前も学籍番号も空の行は無視する（クラスだけ選ばれている行も無視）
        $rows = $request->collect('students')
            ->filter(fn ($row) => is_array($row) && (filled($row['name'] ?? null) || filled($row['student_number'] ?? null)))
            ->values()
            ->all();
        $request->merge(['students' => $rows]);

        $maxGrade = Department::maxYears($request->integer('department_id'));

        $rules = [
            'department_id'              => ['required', 'integer', 'exists:departments,id'],
            'grade'                      => ['required', 'integer', "between:1,{$maxGrade}"],
            'students'                   => ['required', 'array', 'max:200'],
            'students.*.name'            => ['required', 'string', 'max:100'],
            'students.*.furigana'        => ['required', 'string', 'max:300', 'regex:/^[ァ-ヶー  ]+$/u'],
            // distinct:strict … 表の中での重複チェック（strict がないと "001" と "1" が同じ扱いになる）
            'students.*.student_number'  => ['required', 'string', 'max:20', 'distinct:strict,ignore_case', 'unique:students,student_number'],
            // クラスは未定（空）でもよい。選ぶなら、この年度のクラスだけ
            'students.*.school_class_id' => ['nullable', 'integer', Rule::exists('school_classes', 'id')->where('academic_year_id', $year->id)],
            'subject_ids'                => ['nullable', 'array'], // 受講する授業は空でも可
            'subject_ids.*'              => ['integer', 'distinct', Rule::exists('subjects', 'id')->where('academic_year_id', $year->id)],
        ];
        $messages = [
            'students.required'                  => '名前と学籍番号を1人分以上入力してください。',
            'students.*.furigana.regex'          => ':position行目のフリガナは全角カタカナで入力してください。',
            'students.*.student_number.distinct' => ':position行目の学籍番号「:input」が表の中で重複しています。',
            'students.*.student_number.unique'   => ':position行目の学籍番号「:input」は既に登録されています。',
            'grade.between'                      => '学年は、学科の修業年限（:max年）までで選んでください。',
        ];
        $attributes = [
            // :position は「何行目か」（1から数える）に置き換わる
            'department_id'              => '学科',
            'grade'                      => '学年',
            'students'                   => '生徒',
            'students.*.name'            => ':position行目の名前',
            'students.*.furigana'        => ':position行目のフリガナ',
            'students.*.student_number'  => ':position行目の学籍番号',
            'students.*.school_class_id' => ':position行目のクラス',
            'subject_ids'                => '受講する授業',
            'subject_ids.*'              => '受講する授業',
        ];

        // 出席番号は「その行のクラスの中で」重複しないかを見るので、行ごとにルールを作る
        foreach ($rows as $i => $row) {
            $classId = (int) ($row['school_class_id'] ?? 0);
            $line = $i + 1;
            $rules["students.{$i}.attend_number"] = [
                'nullable', 'string', 'regex:/^[1-9][0-9]{0,2}$/', // 1〜999 の数字（「09」と「9」が別の番号にならないように、先頭の 0 は不可）
                Rule::prohibitedIf($classId === 0), // クラスが未定なら、出席番号も入れられない
                Rule::unique('enrollments', 'attend_number')->where('school_class_id', $classId),
            ];
            $messages["students.{$i}.attend_number.regex"] = "{$line}行目の出席番号は、1〜999 の数字で入力してください。";
            $messages["students.{$i}.attend_number.prohibited"] = "{$line}行目の出席番号は、クラスを選んでから入力してください。";
            $messages["students.{$i}.attend_number.unique"] = "{$line}行目の出席番号「:input」の生徒は、そのクラスに既にいます。";
            $attributes["students.{$i}.attend_number"] = "{$line}行目の出席番号";
        }

        $validator = Validator::make($request->all(), $rules, $messages, $attributes);

        // 表の中で、同じクラス・同じ出席番号の行が2つないか
        $validator->after(function ($validator) use ($rows) {
            $seen = []; // 「クラスID|出席番号」 => 最初に出てきた行の番号
            foreach ($rows as $i => $row) {
                // 空の行と、文字・数字でない値（配列など。上のルールでエラーになる）は飛ばす
                if (! is_scalar($row['school_class_id'] ?? null) || ! is_scalar($row['attend_number'] ?? null)
                    || blank($row['school_class_id']) || blank($row['attend_number'])) {
                    continue;
                }
                $key = $row['school_class_id'].'|'.$row['attend_number'];
                if (isset($seen[$key])) {
                    $validator->errors()->add("students.{$i}.attend_number",
                        ($i + 1)."行目の出席番号「{$row['attend_number']}」が、".($seen[$key] + 1).'行目と同じクラスで重複しています。');
                } else {
                    $seen[$key] = $i;
                }
            }
        });

        $data = $validator->validate();
        $subjectIds = array_values(array_unique(array_map('intval', $data['subject_ids'] ?? [])));
        $isActive = $request->boolean('is_active');
        $now = CarbonImmutable::instance($this->clock->now());

        // 1行ずつ create() すると、200人で約600回の SQL を1つのトランザクションの中で流すことになる
        // （その間、生徒・在籍の表の行をロックし続ける）。まとめて INSERT して、SQL を数回にする
        //   生徒 → 学籍番号で ID を読み直す → 在籍 → 受講する授業（student_subject） の順に、BULK_CHUNK 行ずつ
        //   insert() はモデルのイベントを通らないので、モデルがしていたことをここでする
        //     ・created_at・updated_at（Eloquent が入れていた）
        //     ・照合の対象から外す生徒の deactivated_at（Student::booted() が入れていた）
        //     ・照合の索引の版を上げる（FaceIndexObserver::created() がしていた。1回の登録で1回だけ）
        DB::transaction(function () use ($year, $data, $subjectIds, $isActive, $now, $faceVersion): void {
            $rows = $data['students'];

            foreach (array_chunk($rows, self::BULK_CHUNK) as $chunk) {
                Student::query()->insert(array_map(static fn (array $row): array => [
                    'name' => $row['name'],
                    'furigana' => $row['furigana'],
                    'student_number' => $row['student_number'],
                    'is_active' => $isActive,
                    'deactivated_at' => $isActive ? null : $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            // 学籍番号 => 生徒ID（学籍番号は一意。いま入れた行を、このトランザクションの中で読み直す）
            $ids = [];
            foreach (array_chunk(array_column($rows, 'student_number'), self::BULK_CHUNK) as $numbers) {
                $ids += Student::query()->whereIn('student_number', $numbers)->pluck('id', 'student_number')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
            }

            foreach (array_chunk($rows, self::BULK_CHUNK) as $chunk) {
                Enrollment::query()->insert(array_map(static fn (array $row): array => [
                    'student_id' => $ids[$row['student_number']],
                    'academic_year_id' => $year->id,
                    'department_id' => $data['department_id'], // 学科は在籍（年度ごと）に記録する
                    'grade' => $data['grade'],
                    'school_class_id' => $row['school_class_id'] ?? null,
                    'attend_number' => $row['attend_number'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            // 受講する授業（新しい生徒なので、ほかの年度の授業は付いていない。全員に同じ授業）
            if ($subjectIds !== []) {
                $pairs = [];
                foreach ($ids as $studentId) {
                    foreach ($subjectIds as $subjectId) {
                        $pairs[] = ['student_id' => $studentId, 'subject_id' => $subjectId];
                    }
                }
                foreach (array_chunk($pairs, self::BULK_CHUNK) as $chunk) {
                    DB::table('student_subject')->insert($chunk);
                }
            }

            $faceVersion->bump();
        });

        $count = count($data['students']);

        return redirect()->route('admin.students.index', ['year' => $year->year])
            ->with('status', "{$count}人の生徒を登録しました。顔写真は一覧の「顔を登録」から登録してください。");
    }

    // 編集画面（読み取り専用の年度なら、見るだけの画面になる）
    public function edit(Request $request, Student $student): View
    {
        $year = $this->yearOfStudent($request, $student);
        $enrollment = $this->enrollmentOrFail($student, $year);

        $student->load([
            'faceSamples' => fn ($q) => $q->select(['id', 'student_id', 'created_at']),
            'subjects',
        ]);

        return view('admin.students.form', $this->formData($year, $student, $enrollment));
    }

    public function update(Request $request, Student $student): RedirectResponse
    {
        $year = $this->yearOfStudent($request, $student);
        $this->ensureEditable($year);
        $enrollment = $this->enrollmentOrFail($student, $year);
        [$studentData, $enrollmentData, $subjectIds, $subjectRooms] = $this->validated($request, $year, $student, $enrollment);

        DB::transaction(function () use ($student, $enrollment, $year, $studentData, $enrollmentData, $subjectIds, $subjectRooms) {
            $student->update($studentData);
            $enrollment->update($enrollmentData);
            $this->syncSubjects->handle($student, $year, $subjectIds, $subjectRooms);
        });

        // 照合の対象（有効/停止）が変わったときは、Student の observer が照合の索引（FaceIndex）の版を上げる
        return redirect()->route('admin.students.show', [$student, 'year' => $year->year])->with('status', '保存しました。');
    }

    // 顔写真のファイルを消す FaceImageStore は、メソッドの引数で受け取る（コンテナから直接取り出さない）
    public function destroy(Request $request, Student $student, FaceImageStore $images): RedirectResponse
    {
        $year = $this->yearOfStudent($request, $student); // 削除したあとに戻る一覧の年度

        // 読み取り専用の年度に記録がある生徒は削除しない（削除すると、過去の年度の在籍や出席記録まで消えてしまうため）
        $lockedYears = AcademicYear::locked()
            ->whereHas('enrollments', fn ($e) => $e->where('student_id', $student->id))
            ->orderBy('year')
            ->get();
        if ($lockedYears->isNotEmpty()) {
            return back()->with('error', $lockedYears->pluck('label')->join('・')
                .'の記録があるため、削除できません。照合から外すだけなら「照合の対象にする」のチェックを外してください。');
        }

        // 出席記録がある生徒は削除しない（授業の削除と同じ。出席記録は監査のために残す）
        //   データベースでも attendances.student_id を restrictOnDelete にしてあるので、ここを通らない削除も断られる
        //   間違えて登録した生徒（まだ一度も出席を取っていない生徒）だけを削除できる
        if ($student->attendances()->exists()) {
            return back()->with('error', "{$student->name} さんには出席記録があるため、削除できません。"
                .'照合から外すだけなら「照合の対象にする」のチェックを外してください。');
        }

        // 生徒を消してから（顔データ・在籍・受講授業は外部キー制約で一緒に削除される）、
        // 確定したあとで顔写真のファイルとフォルダを消す。DB 側で失敗したときに、写真だけが消えた生徒が残らないように
        // （照合の索引（FaceIndex）は、Student の observer が版を上げる）
        // 写真は、行に入っているパスで消す（生体データ用の鍵（FACE_DATA_KEY）を変えて、フォルダ名の求め方が変わっていても消せるように。FaceImageStore）
        $paths = array_values(array_filter(
            $student->faceSamples()->pluck('image_path')->all(),
            static fn (mixed $path): bool => is_string($path) && $path !== '',
        ));
        DB::transaction(function () use ($student, $images, $paths): void {
            $studentId = $student->id;
            $student->delete();
            DB::afterCommit(static function () use ($images, $paths, $studentId): void {
                $images->delete($paths);
                $images->deleteStudent($studentId);
            });
        });

        return redirect()->route('admin.students.index', ['year' => $year->year])->with('status', '削除しました。');
    }

    // 生徒の画面の年度。指定がなければ、今年度に在籍していれば今年度、いなければその生徒が在籍していた最後の年度
    // （顔写真の登録画面などから、年度を付けずに編集画面へ来たときのため）
    private function yearOfStudent(Request $request, Student $student): AcademicYear
    {
        if ($request->filled('year')) {
            return $this->yearOrFail($request);
        }

        $current = AcademicYear::current();
        if ($current && $student->enrollments()->where('academic_year_id', $current->id)->exists()) {
            return $current;
        }

        $latest = AcademicYear::query()
            ->whereHas('enrollments', fn ($e) => $e->where('student_id', $student->id))
            ->orderByDesc('year')
            ->first();
        abort_if($latest === null, 404, 'この生徒はどの年度にも在籍していません。');

        return $latest;
    }

    // その年度の在籍（その年度に在籍していない生徒なら 404）
    private function enrollmentOrFail(Student $student, AcademicYear $year): Enrollment
    {
        return $student->enrollments()->where('academic_year_id', $year->id)->firstOrFail();
    }

    // その年度のクラス（学年順 → 名前順）
    /** @return \Illuminate\Database\Eloquent\Collection<int, SchoolClass> */
    private function classesOf(AcademicYear $year)
    {
        return $year->schoolClasses()->orderBy('grade')->orderBy('name')->get();
    }

    // その年度の授業（時間割の順）
    //   曜日ごとの「教室と担当教師」の行と教室も読み込む（受講する授業の「教室」の列で、選べる教室と自動の教室に使う）
    /** @return \Illuminate\Database\Eloquent\Collection<int, Subject> */
    private function subjectsOf(AcademicYear $year)
    {
        return Subject::with('schedules.rooms.classroom')->where('subjects.academic_year_id', $year->id)->orderBySchedule()->get();
    }

    // 受講する授業の検索の候補（partials.subject-picker の JS に渡す。時間割の順で、表に追加した行もこの順に並ぶ）
    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, Subject>  $subjects  subjectsOf() の戻り値
     * @return array<int, array{id: int, name: string, schedule: string, grade: int}>
     */
    private function subjectOptions($subjects): array
    {
        return $subjects->map(fn (Subject $subject): array => [
            'id'       => $subject->id,
            'name'     => $subject->name,
            'schedule' => $subject->schedule_label, // 「月曜 1限・水曜 3〜5限」（決まっていなければ「不定期」）
            'grade'    => $subject->grade,
        ])->values()->all();
    }

    // 受講する授業ごとの教室（授業ID => 曜日 => 教室ID）。入力エラーで戻ってきたときは、さっきの入力。そうでなければ、保存してある行
    /** @return array<int, array<int, int>> */
    private function subjectRoomsForForm(Student $student, AcademicYear $year, bool $hasOld): array
    {
        $rooms = [];
        if ($hasOld) {
            foreach (Arr::wrap(old('subject_rooms')) as $subjectId => $days) {
                foreach (Arr::wrap($days) as $day => $classroomId) {
                    if (is_numeric($subjectId) && is_numeric($day) && is_numeric($classroomId)) {
                        $rooms[(int) $subjectId][(int) $day] = (int) $classroomId;
                    }
                }
            }
        } elseif ($student->exists) {
            $rooms = $this->syncSubjects->savedRooms($student, $year);
        }

        return $rooms;
    }

    // フォーム画面に渡すデータ
    /** @return array<string, mixed> */
    private function formData(AcademicYear $year, Student $student, Enrollment $enrollment): array
    {
        // 入力エラーで戻ってきたときは、さっき選んでいたチェック状態を使う
        $hasOld = session()->hasOldInput();

        // 休学・退学の記録（初日の順）。取り消せるのは、初日を含む年度が読み取り専用でないものだけ
        $leaves = $student->exists ? $student->leaves()->orderBy('start_date')->orderBy('id')->get() : collect();
        $years = $leaves->isEmpty() ? collect() : AcademicYear::query()->get();
        $removableLeaveIds = $leaves
            ->filter(fn (StudentLeave $leave): bool => $years
                ->first(fn (AcademicYear $y): bool => $leave->start_date->between($y->start_date, $y->end_date))
                ?->isEditable() ?? true)
            ->pluck('id')
            ->all();

        $subjects = $this->subjectsOf($year);

        return [
            'year'               => $year,
            'student'            => $student,
            'enrollment'         => $enrollment,
            'departments'        => Department::orderBy('id')->get(),
            'maxGrade'           => Department::maxYears(),
            'classes'            => $this->classesOf($year),
            'subjects'           => $subjects,
            'subjectOptions'     => $this->subjectOptions($subjects), // 受講する授業の検索の候補
            'subjectRooms'       => $this->subjectRoomsForForm($student, $year, $hasOld), // 受講する授業ごとの教室
            'leaves'             => $leaves,
            'removableLeaveIds'  => $removableLeaveIds,
            'selectedSubjectIds' => array_map('intval', $hasOld
                ? (array) old('subject_ids', []) // 前回の入力は文字列や null のこともあるので、必ず配列にする
                : ($student->exists ? $student->subjects->where('academic_year_id', $year->id)->pluck('id')->all() : [])),
        ];
    }

    // [生徒の項目, 在籍の項目, 授業IDの配列, 授業ごとの教室（「教室」の列がなければ null）] を返す
    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<int, int>, 3: array<mixed>|null} */
    private function validated(Request $request, AcademicYear $year, ?Student $student = null, ?Enrollment $enrollment = null): array
    {
        $maxGrade = Department::maxYears($request->integer('department_id'));
        $classId = $request->integer('school_class_id'); // 未定なら 0

        $data = $request->validate([
            'name'            => ['required', 'string', 'max:100'],
            'furigana'        => ['required', 'string', 'max:300', 'regex:/^[ァ-ヶー  ]+$/u'],
            'student_number'  => ['required', 'string', 'max:20', Rule::unique('students')->ignore($student)],
            'department_id'   => ['required', 'integer', 'exists:departments,id'],
            'grade'           => ['required', 'integer', "between:1,{$maxGrade}"],
            // クラスは未定でもよい。選ぶなら、この年度のクラスだけ
            'school_class_id' => ['nullable', 'integer', Rule::exists('school_classes', 'id')->where('academic_year_id', $year->id)],
            // 出席番号も未定でもよい。入れるなら、同じクラスの中で重複しない（クラスが未定なら入れられない）
            'attend_number'   => [
                'nullable', 'string', 'regex:/^[1-9][0-9]{0,2}$/', // 1〜999 の数字（「09」と「9」が別の番号にならないように、先頭の 0 は不可）
                Rule::prohibitedIf($classId === 0),
                Rule::unique('enrollments')->where('school_class_id', $classId)->ignore($enrollment),
            ],
            'subject_ids'     => ['nullable', 'array'], // 授業がまだ決まっていない時期もあるので、空でも可
            'subject_ids.*'   => ['integer', 'distinct', Rule::exists('subjects', 'id')->where('academic_year_id', $year->id)],
            // 受講する授業ごとの教室（授業ID => 曜日 => 教室ID）。中身は保存するときに SyncStudentSubjects で確かめる
            'subject_rooms'   => ['nullable', 'array'],
        ], [
            'furigana.regex'           => 'フリガナは全角カタカナで入力してください。',
            'grade.between'            => '学年は、学科の修業年限（:max年）までで選んでください。',
            'attend_number.prohibited' => '出席番号は、クラスを選んでから入力してください。',
            'attend_number.regex'      => '出席番号は、1〜999 の数字で入力してください。',
            'attend_number.unique'     => 'このクラスには、出席番号「:input」の生徒が既にいます。',
        ], [
            'furigana'        => 'フリガナ',
            'department_id'   => '学科',
            'grade'           => '学年',
            'school_class_id' => 'クラス',
            'attend_number'   => '出席番号',
            'subject_ids'     => '受講する授業',
            'subject_ids.*'   => '受講する授業',
            'subject_rooms'   => '受講する授業の教室',
        ]);

        $studentData = Arr::only($data, ['name', 'furigana', 'student_number'])
            + ['is_active' => $request->boolean('is_active')];
        // 学科・学年・クラス・出席番号は、この年度の在籍に記録する（転科したら、その年度の学科を変える）
        $enrollmentData = [
            'department_id'   => $data['department_id'],
            'grade'           => $data['grade'],
            'school_class_id' => $data['school_class_id'] ?? null,
            'attend_number'   => $data['attend_number'] ?? null,
        ];

        // 教室の列がある画面（subject_rooms_listed）からの保存のときだけ、教室を入れ直す
        $subjectRooms = $request->boolean('subject_rooms_listed') ? Arr::wrap($data['subject_rooms'] ?? []) : null;

        return [$studentData, $enrollmentData, array_map('intval', $data['subject_ids'] ?? []), $subjectRooms];
    }
}