<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Roster\ChangeClass;
use App\Actions\Roster\ChangeTaking;
use App\Actions\Roster\OpenedSubjects;
use App\Actions\Roster\SubjectChanges;
use App\Actions\Roster\SyncStudentSubjects;
use App\Http\Controllers\Concerns\ReadsSearchTerm;
use App\Http\Controllers\Concerns\ResolvesStudentYear;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Concerns\UsesClock;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StudentBulkRequest;
use App\Http\Requests\Admin\StudentRequest;
use App\Http\Requests\DateQueryRequest;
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
use App\Services\LessonPlaces;
use App\Services\SubjectClassMap;
use App\Services\TakingPeriod;
use App\Services\TimetableVersion;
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
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 生徒の一覧・追加・編集・削除（管理者のみ）
// クラス・出席番号・学年・受講する授業は年度ごとに違うので、どの画面も「どの年度か」を ?year=2026 で受け取る
//   （フォームでは hidden の year。指定がなければ今年度）
// 過去の年度は読み取り専用。年度の画面で「編集を許可」したときだけ変更できる
// 受講する授業と、授業ごとの教室の保存は SyncStudentSubjects（App\Actions\Roster）
class StudentController extends Controller
{
    use ReadsSearchTerm; // searchTerm()（検索の文字は URL に出さない）
    use ResolvesStudentYear; // yearOfStudent()・enrollmentOrFail()（生徒の保存の入力チェックと同じ決め方）
    use SortsList, UsesAcademicYear;
    use UsesClock; // now()・calendarToday()（いまの時刻は、受付と同じ時計から）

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
        private SyncStudentSubjects $syncSubjects, // 受講する授業と、授業ごとの教室（この年度の、画面で変えた分だけ）
        private ChangeClass $changeClass,          // クラス・出席番号などの在籍（クラスを替えたら、前のクラスにいた期間を残す）
        protected readonly ClockInterface $clock,  // いまの時刻（一覧の「今日」・一括登録の作成日時。テストでは固定した時計を結びつけられる）
    ) {}

    // 一覧：選んだ年度に在籍している生徒だけを出す（卒業生は、過去の年度を選ぶと見える）
    // 検索・学科・学年・クラス・顔写真での絞り込み・並び替え
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }

        $year = $this->yearOrFail($request);

        $q = $this->searchTerm($request, 'students');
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

        $today = $this->now()->startOfDay(); // このリクエストの「今日」は1回だけ取る（ClockInterface）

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
            ->paginate(config()->integer('app.per_page'))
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
            'name' => 'furigana',
            // 学年・出席番号・クラス名は別のテーブル（その年度の在籍）にあるので、サブクエリで取り出して並び替える
            'grade' => Enrollment::select('enrollments.grade')
                ->whereColumn('enrollments.student_id', 'students.id')
                ->where('enrollments.academic_year_id', $year->id),
            // 出席番号は文字列なので、数値に変換してから並べる（9 → 11 の順になるように）
            'attend_number' => Enrollment::selectRaw(Enrollment::ATTEND_NUMBER_AS_NUMBER)
                ->whereColumn('enrollments.student_id', 'students.id')
                ->where('enrollments.academic_year_id', $year->id),
            'class' => SchoolClass::select('school_classes.name')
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

    // 入力のチェックと年度（読み取り専用なら 403）は StudentRequest
    public function store(StudentRequest $request): RedirectResponse
    {
        $year = $request->year();
        $studentData = $request->toStudentAttributes();
        $enrollmentData = $request->toEnrollmentAttributes();
        $subjectIds = $request->subjectIds();
        $subjectRooms = $request->subjectRooms();

        $student = DB::transaction(function () use ($year, $studentData, $enrollmentData, $subjectIds, $subjectRooms) {
            $student = Student::create($studentData);
            $student->enrollments()->create($enrollmentData + ['academic_year_id' => $year->id]);
            $this->syncSubjects->handle($student, $year, $subjectIds, $subjectRooms, new OpenedSubjects);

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

    // カレンダーで表示する週は ?date=（その日を含む週。形は DateQueryRequest で確かめる）
    public function show(DateQueryRequest $request, Student $student, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places): View
    {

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
        $enrollments = $student->enrollments->sortByDesc(fn (Enrollment $enrollment): int => $enrollment->academicYear->year ?? 0)->values();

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
    private function weekCalendar(DateQueryRequest $request, Student $student, Enrollment $enrollment, WeekTimetable $timetable, SubjectClassMap $classMap, LessonPlaces $places): array
    {
        $year = $enrollment->academicYear ?? abort(404); // 在籍には年度がある（年度を消すと在籍も消える）

        // 表示する週（月曜日）。指定がなければ、年度の途中なら今週、年度の外なら年度の最初の週
        $today = $this->calendarToday();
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
            ->with(['academicYear', 'schedules.rooms', 'pastSchedules.rooms'])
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
            'year' => $year,
            'departments' => Department::orderBy('id')->get(),
            'maxGrade' => Department::maxYears(),
            'classes' => $this->classesOf($year),
            'subjects' => $subjects,
            'subjectOptions' => $this->subjectOptions($subjects), // 受講する授業の検索の候補
            // 受講する授業の表に最初から出す授業：入力エラーで戻ってきたときは、さっきチェックしていた授業（最初は空）
            //   前回の入力は文字列や null のこともあるので、必ず配列にする
            'selectedSubjectIds' => self::intIds((array) old('subject_ids', [])),
        ]);
    }

    // 一斉追加の保存（1人でもエラーがあれば、誰も登録しない）
    // 学科と学年は全員共通。クラスと出席番号は、行ごとに入れても空（未定）のままでもよい
    //   入力のチェック（行ごとの出席番号・表の中の重複も）と年度（読み取り専用なら 403）は StudentBulkRequest
    public function bulkStore(StudentBulkRequest $request, FaceIndexVersion $faceVersion, TimetableVersion $timetable, ChangeTaking $taking): RedirectResponse
    {
        $year = $request->year();
        $rows = $request->students();
        $departmentId = $request->integer('department_id');
        $grade = $request->integer('grade');
        $subjectIds = $request->subjectIds();
        $isActive = $request->boolean('is_active');
        $now = $this->now();

        // 1行ずつ create() すると、200人で約600回の SQL を1つのトランザクションの中で流すことになる
        // （その間、生徒・在籍の表の行をロックし続ける）。まとめて INSERT して、SQL を数回にする
        //   生徒 → 学籍番号で ID を読み直す → 在籍 → 受講する授業（student_subject） の順に、BULK_CHUNK 行ずつ
        //   insert() はモデルのイベントを通らないので、モデルがしていたことをここでする
        //     ・created_at・updated_at（Eloquent が入れていた）
        //     ・照合の対象から外す生徒の deactivated_at（Student::booted() が入れていた）
        //     ・照合の索引の版を上げる（FaceIndexObserver::created() がしていた。1回の登録で1回だけ）
        //     ・名簿の版を上げる（RosterObserver::saved() がしていた。1回の登録で1回だけ）
        DB::transaction(function () use ($year, $rows, $departmentId, $grade, $subjectIds, $isActive, $now, $faceVersion, $timetable, $taking): void {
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
                    ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
                    ->all();
            }

            foreach (array_chunk($rows, self::BULK_CHUNK) as $chunk) {
                Enrollment::query()->insert(array_map(static fn (array $row): array => [
                    'student_id' => $ids[$row['student_number']],
                    'academic_year_id' => $year->id,
                    'department_id' => $departmentId, // 学科は在籍（年度ごと）に記録する
                    'grade' => $grade,
                    'school_class_id' => $row['school_class_id'] ?? null,
                    'attend_number' => $row['attend_number'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            // 受講する授業（新しい生徒なので、前の受講の期間はない。全員に同じ授業）
            //   もう出欠を取り始めている授業は、今日から受ける（編入生に、受けていないコマの欠席を付けないため。ChangeTaking::changeDays()）
            if ($subjectIds !== []) {
                $starts = $taking->changeDays($subjectIds);
                $pairs = [];
                foreach ($ids as $studentId) {
                    foreach ($subjectIds as $subjectId) {
                        $pairs[] = ['student_id' => $studentId, 'subject_id' => $subjectId, 'starts_on' => $starts[$subjectId]];
                    }
                }
                foreach (array_chunk($pairs, self::BULK_CHUNK) as $chunk) {
                    DB::table('student_subject')->insert($chunk);
                }
            }

            $faceVersion->bump();
            $timetable->bumpRoster();
        });

        $count = count($rows);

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

    // 入力のチェックと、年度（読み取り専用なら 403）・その年度の在籍（なければ 404）は StudentRequest
    public function update(StudentRequest $request, Student $student): RedirectResponse
    {
        $year = $request->year();
        $enrollment = $request->enrollment() ?? abort(404);
        $studentData = $request->toStudentAttributes();
        $enrollmentData = $request->toEnrollmentAttributes();
        $subjectIds = $request->subjectIds();
        $subjectRooms = $request->subjectRooms();
        $opened = $request->openedSubjects();
        $classSince = $request->classSince();

        $changes = DB::transaction(function () use ($student, $enrollment, $year, $studentData, $enrollmentData, $classSince, $subjectIds, $subjectRooms, $opened): SubjectChanges {
            $student->update($studentData);
            $this->changeClass->handle($enrollment, $enrollmentData, $classSince); // クラスを替えたら、前のクラスにいた期間を残す

            return $this->syncSubjects->handle($student, $year, $subjectIds, $subjectRooms, $opened);
        });

        // 照合の対象（有効/停止）が変わったときは、Student の observer が照合の索引（FaceIndex）の版を上げる
        return redirect()->route('admin.students.show', [$student, 'year' => $year->year])->with('status', '保存しました。'.$changes->message());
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
            return back()->with('error', $lockedYears->map(static fn (AcademicYear $y): string => $y->label)->join('・')
                .'の記録があるため、削除できません。照合から外すだけなら「照合の対象にする」のチェックを外してください。');
        }

        // 生徒を消してから（顔データ・在籍・受講授業は外部キー制約で一緒に削除される）、
        // 確定したあとで顔写真のファイルとフォルダを消す。DB 側で失敗したときに、写真だけが消えた生徒が残らないように
        // （照合の索引（FaceIndex）は、Student の observer が版を上げる）
        // 写真は、行に入っているパスで消す（生体データ用の鍵（FACE_DATA_KEY）を変えて、フォルダ名の求め方が変わっていても消せるように。FaceImageStore）
        //
        // 出席・出欠の変更・入校証のタッチ・照合ログがある生徒は削除しない（だれの記録だったかが、わからなくなるため。Student::hasRecords()）
        //   間違えて登録した生徒（まだ一度も使っていない生徒）だけを削除できる。教師・カメラ・入校証の削除と同じ
        // 行をロックしてから調べて、同じトランザクションで消す
        //   （記録を書く側は、外部キーの確認でこの行のロックを待つ。調べたあと・消す前に、新しい記録が入ることはない）
        $deleted = DB::transaction(static function () use ($student, $images): bool {
            Student::query()->whereKey($student->id)->lockForUpdate()->firstOrFail(['id']);
            if ($student->hasRecords()) {
                return false;
            }

            $paths = array_values(array_filter(
                $student->faceSamples()->pluck('image_path')->all(),
                static fn (mixed $path): bool => is_string($path) && $path !== '',
            ));
            $studentId = $student->id;
            $student->delete();
            DB::afterCommit(static function () use ($images, $paths, $studentId): void {
                $images->delete($paths);
                $images->deleteStudent($studentId);
            });

            return true;
        });
        if (! $deleted) {
            return back()->with('error', "{$student->name} さんには、出席・入校証のタッチ・顔の照合の記録があるため、削除できません。"
                .'照合から外すだけなら「照合の対象にする」のチェックを外してください。');
        }

        return redirect()->route('admin.students.index', ['year' => $year->year])->with('status', '削除しました。');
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
            'id' => $subject->id,
            'name' => $subject->name,
            'schedule' => $subject->schedule_label, // 「月曜 1限・水曜 3〜5限」（決まっていなければ「不定期」）
            'grade' => $subject->grade,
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
        //   新しい生徒（まだ保存していない）は記録がないので、SQL を出さない
        $leaves = $student->exists
            ? $student->leaves()->orderBy('start_date')->orderBy('id')->get()
            : (new StudentLeave)->newCollection();
        $removableLeaveIds = [];
        if ($leaves->isNotEmpty()) {
            $years = AcademicYear::query()->get();
            $removableLeaveIds = $leaves
                ->filter(fn (StudentLeave $leave): bool => $years
                    ->first(fn (AcademicYear $y): bool => $leave->start_date->between($y->start_date, $y->end_date))
                    ?->isEditable() ?? true)
                ->map(static fn (StudentLeave $leave): int => $leave->id)
                ->values()
                ->all();
        }

        $subjects = $this->subjectsOf($year);

        return [
            'year' => $year,
            'student' => $student,
            'enrollment' => $enrollment,
            'departments' => Department::orderBy('id')->get(),
            'maxGrade' => Department::maxYears(),
            'classes' => $this->classesOf($year),
            'subjects' => $subjects,
            'subjectOptions' => $this->subjectOptions($subjects), // 受講する授業の検索の候補
            'subjectRooms' => $this->subjectRoomsForForm($student, $year, $hasOld), // 受講する授業ごとの教室
            // 画面を開いたときの、受講する授業と教室（入力エラーで戻ってきたときは、最初に開いたときのまま。その間の変更を戻さないように）
            'subjectsBefore' => $hasOld && is_string(old('subjects_before'))
                ? old('subjects_before')
                : OpenedSubjects::toJson(
                    self::intIds($student->exists ? $student->subjects->where('academic_year_id', $year->id)->pluck('id')->all() : []),
                    $this->subjectRoomsForForm($student, $year, false),
                ),
            'classHistory' => $this->classHistoryForForm($year, $enrollment), // 前のクラスと、いまのクラスになった日
            'leaves' => $leaves,
            'removableLeaveIds' => $removableLeaveIds,
            'selectedSubjectIds' => self::intIds($hasOld
                ? (array) old('subject_ids', []) // 前回の入力は文字列や null のこともあるので、必ず配列にする
                : ($student->exists ? $student->subjects->where('academic_year_id', $year->id)->pluck('id')->all() : [])),
        ];
    }

    /**
     * クラスを替えた日の欄の値（在籍がまだない＝生徒の追加なら null。欄を出さない）
     *   past    … 前のクラス（古い順。クラス名と、最後の日）
     *   since   … いまのクラスになった日（年度の最初からなら ''）
     *   default … クラスを選び直したときの初期値（もう出欠を取り始めていれば今日、まだなら ''）
     *
     * @return array{past: list<array{name: string, until: string}>, since: string, default: string, min: string, max: string}|null
     */
    private function classHistoryForForm(AcademicYear $year, Enrollment $enrollment): ?array
    {
        if (! $enrollment->exists) {
            return null;
        }
        $history = $this->changeClass->historyOf($enrollment);
        $classes = SchoolClass::query()->whereKey(array_column($history['past'], 'class_id'))->get(['id', 'name'])->keyBy('id');
        $forForm = static fn (string $day): string => $day === TakingPeriod::FROM_START ? '' : $day;

        return [
            'past' => array_map(static fn (array $past): array => [
                'name' => $classes->get($past['class_id'])->name ?? '',
                'until' => CarbonImmutable::parse($past['ends_on'])->format('Y/m/d'),
            ], $history['past']),
            'since' => $forForm($history['since']),
            'default' => $forForm($this->changeClass->changeDay($enrollment)),
            'min' => $year->start_date->toDateString(),
            'max' => min($this->now()->toDateString(), $year->end_date->toDateString()),
        ];
    }

    /**
     * 送られてきた ID の一覧を、整数の一覧にする（数字でない値は 0。前回の入力・pluck() の値は mixed のため）
     *
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private static function intIds(array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids));
    }
}
