<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Roster\SyncSubjectStudents;
use App\Actions\Subjects\OpenedSubject;
use App\Actions\Subjects\SubjectInput;
use App\Exceptions\RosterChanged;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SubjectRequest;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\Teacher;
use App\Queries\SubjectSearch;
use App\Services\LessonPlaces;
use App\Support\OldInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

// 授業は年度ごとに別のもの。一覧と追加は ?year=2026 の年度（なければ今年度）、編集はその授業の年度で行う
// 過去の年度は読み取り専用（年度の画面で「編集を許可」したときだけ変更できる）
// 受けるクラス・受講生・受講生ごとの教室の保存は SyncSubjectStudents（App\Actions\Roster）
// 一覧の検索・絞り込みは SubjectSearch（App\Queries）
// 入力のチェックは SubjectRequest（App\Http\Requests\Admin）。送られてきた値は SubjectInput（App\Actions\Subjects）にそろえる
class SubjectController extends Controller
{
    use SortsList; // applySort()
    use UsesAcademicYear; // yearOrFail()・ensureEditable()

    private const NAMES_IN_MESSAGE = 5; // 受講生が変わっていたときのメッセージに、名前を何人まで出すか

    public function __construct(private readonly SyncSubjectStudents $syncStudents) {}

    // 一覧（検索・期間・時限・学年・クラス・受講生徒数での絞り込み・並び替え）
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->yearOrFail($request);

        // 検索・期間・時限・学年・クラス・受講生徒数での絞り込み（おかしな値は「すべて」にそろえる。SubjectSearch）
        $search = new SubjectSearch($request, $year);
        $query = $search->apply(Subject::query()
            ->where('subjects.academic_year_id', $year->id) // 選んでいる年度の授業だけ
            ->with([
                'schedules',
                'teachers' => fn ($q) => $q->orderBy('name'),
                'schoolClasses' => fn ($q) => $q->orderBy('name'),
            ])
            ->withCount(['students' => Subject::enrolledStudentsOnly()])); // 受講生徒数（授業の年度に在籍している生徒だけ。$subject->students_count で使える。並び替えにも使う）

        // 並び替え（何も指定がなければ時間割の順）
        [$sort, $direction] = $this->applySort($query, $request, $this->sortColumns(), 'schedule');

        $subjects = $query
            ->orderBySchedule() // 同じ値どうしは時間割の順 → 授業名の順
            ->orderBy('id')
            ->paginate(config('app.per_page'))
            ->withQueryString();

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.subjects.partials.list' : 'admin.subjects.index';

        return response()
            ->view($view, [
                'year' => $year,
                'subjects' => $subjects,
                'classes' => $year->schoolClasses()->orderBy('grade')->orderBy('name')->get(), // クラスの選択肢（その年度のクラスだけ）
                // 絞り込みの選択肢と、いま選んでいる値（terms・maxPeriod・maxGrade・studentRanges・q・term・period・grade・classId・students・filtering）
                ...$search->viewData(),
                ...compact('sort', 'direction'),
            ])
            // 同じ URL で「ページ全体」と「表だけ」を返し分けるので、ブラウザのキャッシュで混ざらないようにする
            ->header('Vary', 'X-Requested-With');
    }

    // 一覧で並び替えできる列（URL の ?sort= に使うキー => 並び替えに使う列）
    // クラスと担当の教師は、複数あるときは名前がいちばん前のもの（一覧に出している順の先頭）で並べる
    /** @return array<string, mixed> */
    private function sortColumns(): array
    {
        return [
            // 期間：開始日の順（通年の授業は開始日が空なので、昇順では先頭、降順では最後になる）
            'term' => 'start_date',
            // 時限：いちばん早い曜日・時限の順（scopeOrderBySchedule と同じ。月曜1限 → 100＋1 = 101）
            'schedule' => SubjectSchedule::selectRaw('min(day_of_week * 100 + period_start)')
                ->whereColumn('subject_schedules.subject_id', 'subjects.id'),
            'name' => 'name',
            // クラス・担当の教師は別のテーブル（中間テーブル）にあるので、サブクエリで取り出して並び替える
            'class' => SchoolClass::selectRaw('min(school_classes.name)')
                ->join('school_class_subject', 'school_class_subject.school_class_id', '=', 'school_classes.id')
                ->whereColumn('school_class_subject.subject_id', 'subjects.id'),
            'students' => 'students_count', // withCount('students') で作られる「受講生徒数」の列
            'teacher' => Teacher::selectRaw('min(teachers.name)')
                ->join('subject_teacher', 'subject_teacher.teacher_id', '=', 'teachers.id')
                ->whereColumn('subject_teacher.subject_id', 'subjects.id'),
        ];
    }

    public function create(Request $request): View
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);

        return view('admin.subjects.form', $this->formData($year, new Subject(['grade' => 1, 'rooms_by_class' => false])));
    }

    // 入力のチェックと年度（読み取り専用なら 403）は SubjectRequest。保存する値は toInput()（SubjectInput）
    public function store(SubjectRequest $request): RedirectResponse
    {
        $year = $request->year();
        $input = $request->toInput();

        [$subject, $counts] = DB::transaction(function () use ($year, $input): array {
            $subject = $year->subjects()->create($input->attributes);
            $subject->teachers()->sync($input->teacherIds);
            $this->saveSchedules($subject, $input->schedules);

            return [$subject, $this->syncStudents->handle($subject, $input->classIds, $input->students)];
        });

        return redirect()->route('admin.subjects.show', [$subject, 'year' => $year->year])
            ->with('status', "「{$subject->name}（{$subject->schedule_label}）」を追加しました。".$this->studentsMessage($counts));
    }

    // 編集画面（読み取り専用の年度の授業なら、見るだけの画面になる）
    public function edit(Subject $subject): View
    {
        return view('admin.subjects.form', $this->formData($subject->academicYear, $subject));
    }

    public function show(Subject $subject, LessonPlaces $places): View
    {
        // 生徒数は、授業の年度に在籍している受講生だけ（一覧・受付・出席一覧と同じ数え方）
        $subject->loadCount(['students' => Subject::enrolledStudentsOnly()]);

        // 受講生の一覧（上の生徒数と同じ生徒）。学科・学年・クラス・出席番号は、授業の年度の在籍にある
        //   並びは、クラス（学年 → クラス名）→ 出席番号の順（数字として並べる）。未定はそれぞれ最後
        $enrollments = Enrollment::query()
            ->where('enrollments.academic_year_id', $subject->academic_year_id)
            ->whereIn('enrollments.student_id', $subject->students()->select('students.id'))
            ->leftJoin('school_classes', 'school_classes.id', '=', 'enrollments.school_class_id')
            ->with(['student', 'department', 'schoolClass'])
            ->orderByRaw('enrollments.school_class_id is null')
            ->orderBy('school_classes.grade')
            ->orderBy('school_classes.name')
            ->orderByRaw('enrollments.attend_number is null')
            ->orderByRaw(Enrollment::ATTEND_NUMBER_AS_NUMBER)
            ->orderBy('enrollments.id')
            ->get(['enrollments.*']);

        // 受講生の教室（生徒ごとに選んだ教室 → なければクラスの教室。教室のカメラの受付と同じ決め方）
        $subject->load('schedules.rooms');
        $roomsOf = $places->forTakers($subject, $this->syncStudents->savedRooms($subject));

        return view('admin.subjects.show', compact('subject', 'enrollments', 'roomsOf'));
    }

    public function update(SubjectRequest $request, Subject $subject): RedirectResponse
    {
        $year = $request->year(); // 授業の年度
        $input = $request->toInput();

        try {
            $counts = $this->save($subject, $input, $request->opened());
        } catch (RosterChanged $changed) {
            return $this->backToChangedRoster($request, $subject, $changed);
        }

        return redirect()->route('admin.subjects.show', [$subject, 'year' => $year->year])
            ->with('status', '保存しました。'.$this->studentsMessage($counts));
    }

    /**
     * 授業の編集を保存する。[受講生になった人数, 受講生から外れた人数] を返す
     *
     * @param  OpenedSubject|null  $opened  画面を開いたときの値（この画面で変えていない教室・担当教師は、いまの値のままにする）
     * @return array{0: int, 1: int}
     *
     * @throws RosterChanged 画面を開いたあとで、受講生が変わっていた（何も保存しない）
     */
    private function save(Subject $subject, SubjectInput $input, ?OpenedSubject $opened): array
    {
        return DB::transaction(function () use ($subject, $input, $opened): array {
            $this->syncStudents->ensureNotChanged($subject, $input->students);
            $input = $opened?->merge($input, OpenedSubject::of($subject, $this->syncStudents->savedRooms($subject))) ?? $input;
            $subject->update($input->attributes);
            $subject->teachers()->sync($input->teacherIds); // 担当教師（一覧にない教師は外れる）
            // 曜日・時限は、いったん全部消して作り直す（出席記録は「授業・日付・時限」で残っているので消えない）
            // 教室と担当教師の行（subject_schedule_rooms）は、外部キー制約で一緒に消える
            SubjectSchedule::where('subject_id', $subject->id)->delete();
            $this->saveSchedules($subject, $input->schedules);

            return $this->syncStudents->handle($subject, $input->classIds, $input->students);
        });
    }

    /**
     * 画面を開いたあとで受講生が変わっていたとき：保存しないで、さっきの入力のまま、授業の画面に戻す
     *   「生徒入力」の表だけは、いまの受講生に合わせる（増えた生徒はチェックを付けて入れ、外れた生徒はチェックを外す。
     *   この画面で付け外しした分は、そのまま）。次に保存するときは、いまの受講生と比べる（students_before）
     */
    private function backToChangedRoster(SubjectRequest $request, Subject $subject, RosterChanged $changed): RedirectResponse
    {
        $input = $request->except(OldInput::DONT_FLASH);
        $ids = array_diff(array_map('intval', array_filter(Arr::wrap($input['student_ids'] ?? []), 'is_numeric')), $changed->removed);
        $input['student_ids'] = array_values(array_unique([...$ids, ...$changed->added]));
        $input['student_starts'] = array_intersect_key($this->syncStudents->startsForForm($subject), array_flip($changed->added))
            + Arr::wrap($input['student_starts'] ?? []);
        $input['student_rooms'] = array_intersect_key($this->syncStudents->savedRooms($subject), array_flip($changed->added))
            + Arr::wrap($input['student_rooms'] ?? []);
        $input['students_before'] = json_encode($changed->current, JSON_THROW_ON_ERROR);

        $names = static function (array $ids): string {
            $names = Student::query()->whereKey(array_slice($ids, 0, self::NAMES_IN_MESSAGE))->orderBy('student_number')->pluck('name')->all();

            return implode('・', array_map(strval(...), array_filter($names, is_string(...)))).(count($ids) > self::NAMES_IN_MESSAGE ? ' ほか'.(count($ids) - self::NAMES_IN_MESSAGE).'人' : '');
        };
        $what = array_filter([
            $changed->added === [] ? null : "増えた生徒：{$names($changed->added)}",
            $changed->removed === [] ? null : "外れた生徒：{$names($changed->removed)}",
        ]);

        return back()->withInput($input)->withErrors([
            'student_ids' => '画面を開いたあとで、ほかの画面から受講生が変わったため、保存しませんでした（'.implode('、', $what).'）。'
                .'「生徒入力」の表を、いまの受講生に合わせました。確かめてから、もう一度保存してください。',
        ]);
    }

    public function destroy(Subject $subject): RedirectResponse
    {
        $year = $subject->academicYear;
        $this->ensureEditable($year);

        // 出席記録が残っている授業は削除できない（記録が消えてしまうため）
        if ($subject->attendances()->exists()) {
            return back()->with('error', "「{$subject->name}」には出席記録があるため削除できません。");
        }

        $subject->delete(); // 生徒の受講・教師の担当・クラスの設定は外部キー制約で一緒に削除される

        return redirect()->route('admin.subjects.index', ['year' => $year->year])->with('status', '削除しました。');
    }

    // 曜日・時限と、その曜日の「教室と担当教師」の行を保存する
    /** @param  list<array{day_of_week: int, period_start: int, period_end: int, rooms: list<array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>}>  $schedules  SubjectInput::$schedules */
    private function saveSchedules(Subject $subject, array $schedules): void
    {
        foreach ($schedules as $schedule) {
            $subject->schedules()
                ->create([
                    'day_of_week' => $schedule['day_of_week'],
                    'period_start' => $schedule['period_start'],
                    'period_end' => $schedule['period_end'],
                ])
                ->rooms()
                ->createMany($schedule['rooms']);
        }
    }

    // 保存のあとのメッセージに足す文（受講生が増えた・減ったとき）
    /** @param  array{0: int, 1: int}  $counts  [受講生になった人数, 受講生から外れた人数] */
    private function studentsMessage(array $counts): string
    {
        [$added, $removed] = $counts;

        return match (true) {
            $added > 0 && $removed > 0 => "受講生を{$added}人追加し、{$removed}人外しました。",
            $added > 0 => "受講生を{$added}人追加しました。",
            $removed > 0 => "受講生を{$removed}人外しました。",
            default => '',
        };
    }

    // フォーム画面に渡すデータ（授業と、教師・学科・クラス・教室の選択肢）
    /** @return array<string, mixed> */
    private function formData(AcademicYear $year, Subject $subject): array
    {
        $hasOld = session()->hasOldInput(); // 入力エラーで戻ってきたか

        // 検索に使う教師の一覧（パスワードなどは渡さない）
        $teachers = Teacher::orderBy('name')->get(['id', 'name', 'login_id']);
        // 検索に使うクラスの一覧（その年度のクラスだけ。学年 → クラス名の順）
        $classes = $year->schoolClasses()->withCount('enrollments')->orderBy('grade')->orderBy('name')->get();

        // 選ばれている担当教師・クラス（入力エラーで戻ってきたときは、さっき選んでいたもの）
        // （前回の入力は文字列のこともあるので、intval で数字にそろえる）
        $teacherIds = array_map('intval', $hasOld
            ? (array) old('teacher_ids', [])
            : ($subject->exists ? $subject->teachers->pluck('id')->all() : []));
        $classIds = array_map('intval', $hasOld
            ? (array) old('class_ids', [])
            : ($subject->exists ? $subject->schoolClasses->pluck('id')->all() : []));
        // 学科と学年の組（生徒をまとめて表に入れるためだけに選ぶもので、授業には保存しない。入力エラーで戻ってきたときだけ、さっき選んでいたものを出す）
        $groups = $this->groupOptions($year);
        $groupIds = array_map('intval', array_filter(Arr::wrap(old('department_groups')), 'is_numeric'));
        // 受講生（「生徒入力」の表でチェックが付いている生徒）
        $studentIds = array_map('intval', $hasOld
            ? (array) old('student_ids', [])
            : ($subject->exists ? $subject->students()->pluck('students.id')->all() : []));

        return [
            'year' => $year,
            'maxGrade' => Department::maxYears(),
            'subject' => $subject,
            'classrooms' => Classroom::orderBy('floor')->orderBy('name')->get(), // 階 → 教室名の順
            'selectedTeachers' => $teachers->whereIn('id', $teacherIds)->values(),
            'selectedClasses' => $classes->whereIn('id', $classIds)->values(),
            'selectedGroups' => array_values(array_filter($groups, static fn (array $group): bool => in_array($group['id'], $groupIds, true))),
            // ---- ここから下は JavaScript に渡す（@json） ----
            'teacherOptions' => $teachers->map->only(['id', 'name', 'login_id'])->values(),
            'groupOptions' => $groups,
            'classOptions' => $classes->map(fn ($class) => [
                'id' => $class->id,
                'name' => $class->name,
                'grade' => $class->grade,
                'classroom_id' => $class->classroom_id,   // ホームルームの教室（クラスを選んだときの、教室の初期値）
                'students' => $class->enrollments_count,  // 生徒の人数
            ])->values(),
            'rooms' => $this->roomsForForm($subject, $hasOld),
            // 「生徒入力」の表（admin.subjects.partials.student-picker）
            'studentOptions' => $this->studentOptions($year, $subject), // 検索の候補（クラスの生徒を表に入れるのにも使う）
            'selectedStudentIds' => array_values(array_unique($studentIds)),
            'studentRooms' => $this->studentRoomsForForm($subject, $hasOld), // 受講生ごとの教室
            'studentStarts' => $this->studentStartsForForm($subject, $hasOld), // 受講を始める日（生徒ID => 日付。年度の最初からなら ''）
            'defaultStart' => $this->syncStudents->defaultStartForForm($subject), // これから足す生徒の、受講を始める日の初期値
            // 画面を開いたときの受講生（入力エラーで戻ってきたときは、最初に開いたときのまま。その間の変更にも気づけるように）
            'studentsBefore' => $hasOld && is_string(old('students_before'))
                ? old('students_before')
                : json_encode($subject->exists ? $subject->students()->pluck('students.id')->all() : [], JSON_THROW_ON_ERROR),
            // 画面を開いたときの、クラスと、教室と担当教師の行・受講生ごとの教室（同じく、最初に開いたときのまま）
            'schedulesBefore' => $hasOld && is_string(old('schedules_before'))
                ? old('schedules_before')
                : ($subject->exists ? OpenedSubject::of($subject, $this->syncStudents->savedRooms($subject)) : new OpenedSubject([], [], []))->toJson(),
        ];
    }

    // 学科と学年の組の候補：その年度に在籍している生徒がいる組だけ（学科の登録順 → 学年の順）。選ぶと、その生徒を全員「生徒入力」の表に入れる
    //   id … groupId()。生徒の候補（studentOptions()）の group と比べる ／ students … その年度に在籍している生徒の人数
    /** @return list<array{id: int, name: string, students: int}> */
    private function groupOptions(AcademicYear $year): array
    {
        $counts = Enrollment::query()
            ->where('academic_year_id', $year->id)
            ->groupBy('department_id', 'grade')
            ->orderBy('department_id')
            ->orderBy('grade')
            ->toBase()
            ->get(['department_id', 'grade', DB::raw('count(*) as students')]);
        $names = [];
        foreach (Department::query()->get(['id', 'name']) as $department) {
            $names[$department->id] = $department->name;
        }

        $groups = [];
        foreach ($counts as $row) {
            if (! is_numeric($row->department_id) || ! is_numeric($row->grade) || ! is_numeric($row->students)) {
                continue; // どれも空にならない列なので、ここには来ない
            }
            $groups[] = [
                'id' => self::groupId((int) $row->department_id, (int) $row->grade),
                'name' => ($names[(int) $row->department_id] ?? '').' '.(int) $row->grade.'年',
                'students' => (int) $row->students,
            ];
        }

        return $groups;
    }

    // 学科と学年の組を表す番号（画面の「検索して選ぶ欄」が、候補を1つの数字で見分けるため。学年は1桁なので、重ならない）
    private static function groupId(int $departmentId, int $grade): int
    {
        return $departmentId * 100 + $grade;
    }

    // 「生徒入力」の検索の候補：その年度に在籍している生徒と、いまの受講生（クラス名の順 → 学籍番号の順。クラス未定は最後）
    //   group    … その年度の学科と学年の組（groupId()。在籍していなければ null）。学科を選んだときに、その生徒を表に入れるのに使う
    //   class_id … その年度のクラス（クラス未定なら null）。クラスを選んだときに、そのクラスの生徒を表に入れるのに使う
    //   class    … その年度のクラス名。その年度に在籍していない受講生（卒業生など）は「在籍なし」
    //              （保存すると入力のチェックで断られるので、表のどの生徒のチェックを外せばよいかがわかるように）
    /** @return array<int, array{id: int, name: string, furigana: string, number: string, group: int|null, class_id: int|null, class: string}> */
    private function studentOptions(AcademicYear $year, Subject $subject): array
    {
        $students = Student::query()
            ->where(fn ($query) => $query
                ->whereHas('enrollments', fn ($e) => $e->where('academic_year_id', $year->id))
                ->when($subject->exists, fn ($q) => $q->orWhereHas('subjects', fn ($s) => $s->whereKey($subject->id))))
            ->with(['enrollments' => fn ($e) => $e->where('academic_year_id', $year->id)->with('schoolClass')])
            ->get(['id', 'name', 'furigana', 'student_number']);

        return $students
            ->map(function (Student $student): array {
                $enrollment = $student->enrollments->first(); // その年度の在籍（在籍していなければ null）
                $class = $enrollment?->schoolClass;

                return [
                    'id' => $student->id,
                    'name' => $student->name,
                    'furigana' => $student->furigana,
                    'number' => $student->student_number,
                    'group' => $enrollment === null ? null : self::groupId($enrollment->department_id, $enrollment->grade),
                    'class_id' => $class?->id,
                    'class' => $class->name ?? ($enrollment === null ? '在籍なし' : ''),
                ];
            })
            ->sortBy(fn (array $student) => [$student['class_id'] === null ? "\u{FFFF}" : $student['class'], $student['number']])
            ->values()
            ->all();
    }

    // 受講生ごとの教室（生徒ID => 曜日 => 教室ID）。入力エラーで戻ってきたときは、さっきの入力。そうでなければ、保存してある行
    /** @return array<int, array<int, int>> */
    private function studentRoomsForForm(Subject $subject, bool $hasOld): array
    {
        $rooms = [];
        if ($hasOld) {
            foreach (Arr::wrap(old('student_rooms')) as $studentId => $days) {
                foreach (Arr::wrap($days) as $day => $classroomId) {
                    if (is_numeric($studentId) && is_numeric($day) && is_numeric($classroomId)) {
                        $rooms[(int) $studentId][(int) $day] = (int) $classroomId;
                    }
                }
            }
        } elseif ($subject->exists) {
            $rooms = $this->syncStudents->savedRooms($subject);
        }

        return $rooms;
    }

    // 受講を始める日（生徒ID => 日付。年度の最初からなら ''）。入力エラーで戻ってきたときは、さっきの入力
    /** @return array<int, string> */
    private function studentStartsForForm(Subject $subject, bool $hasOld): array
    {
        if (! $hasOld) {
            return $subject->exists ? $this->syncStudents->startsForForm($subject) : [];
        }

        $starts = [];
        foreach (Arr::wrap(old('student_starts')) as $studentId => $day) {
            if (is_numeric($studentId)) {
                $starts[(int) $studentId] = is_string($day) ? $day : '';
            }
        }

        return $starts;
    }

    // 画面に出す「教室と担当教師」の行（曜日 => 行の配列）
    // 入力エラーで戻ってきたときは、さっきの入力。そうでなければ、保存してある行
    /** @return array<int, array<int, array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>> */
    private function roomsForForm(Subject $subject, bool $hasOld): array
    {
        $rooms = [];
        if ($hasOld) {
            foreach (Arr::wrap(old('schedules')) as $day => $schedule) {
                foreach (Arr::wrap($schedule['rooms'] ?? []) as $room) {
                    $rooms[(int) $day][] = SubjectInput::roomRow(Arr::wrap($room));
                }
            }
        } elseif ($subject->exists) {
            foreach ($subject->schedules()->with('rooms')->get() as $schedule) {
                $rooms[$schedule->day_of_week] = $schedule->rooms
                    ->map(fn ($room) => SubjectInput::roomRow($room->only(['school_class_id', 'classroom_id', 'teacher_id'])))
                    ->all();
            }
        }

        return $rooms;
    }
}
