<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\FiltersSubjects;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\Teacher;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// 授業は年度ごとに別のもの。一覧と追加は ?year=2026 の年度（なければ今年度）、編集はその授業の年度で行う
// 過去の年度は読み取り専用（年度の画面で「編集を許可」したときだけ変更できる）
class SubjectController extends Controller
{
    // 受講生ごとの教室（授業・生徒・曜日 => 教室）。授業の画面の「生徒入力」で選ぶ
    private const STUDENT_ROOMS = 'subject_student_rooms';

    use FiltersSubjects; // 期間・時限・受講生徒数での絞り込み（STUDENT_RANGES・termOptions() など。教師の担当授業一覧と共通）
    use SortsList; // applySort()
    use UsesAcademicYear; // yearOrFail()・ensureEditable()

    // 一覧（検索・期間・時限・学年・クラス・受講生徒数での絞り込み・並び替え）
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->yearOrFail($request);

        // 検索の文字（空のときや、URL をいじって文字以外が送られてきたときは絞り込まない）
        // 空白（全角の空白も）で区切って、キーワードごとに分ける（例：「数学 山田」→ 両方に当てはまる授業だけ）
        $input = $request->query('q');
        $q = is_string($input) ? trim($input) : '';
        $keywords = preg_split('/[\s　]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // 期間：この年度の授業にある期間（選択肢のキー）だけ受け付ける。それ以外は「すべて」
        $terms = $this->termOptions($year->subjects());
        $term = $this->termChoice($request, $terms);
        // 時限・学年：範囲の外や数字以外は 0（すべて）
        $maxPeriod = Subject::maxPeriod();
        $period = $this->periodChoice($request);
        $maxGrade = Department::maxYears();
        $grade = $request->integer('grade');
        if ($grade < 1 || $grade > $maxGrade) {
            $grade = 0;
        }
        // クラス：'none' ならクラスを選んでいない授業だけ。数字ならそのクラスの授業。どちらでもなければ 0（すべて）
        $classId = $request->query('class_id') === 'none' ? 'none' : $request->integer('class_id');
        // 受講生徒数：STUDENT_RANGES のキーだけ受け付ける。それ以外は「すべて」
        $students = $this->studentsChoice($request);

        $query = Subject::query()
            ->where('subjects.academic_year_id', $year->id) // 選んでいる年度の授業だけ
            ->with([
                'schedules',
                'teachers' => fn ($q) => $q->orderBy('name'),
                'schoolClasses' => fn ($q) => $q->orderBy('name'),
            ])
            ->withCount('students') // 受講生徒数（$subject->students_count で使える。並び替えにも使う）
            ->when($term !== '', fn ($w) => $this->whereTerm($w, $term))
            // その時限を含む曜日がある授業（例：3限 → 「水曜 3〜5限」の授業も入る）
            ->when($period > 0, fn ($w) => $this->wherePeriod($w, $period))
            ->when($grade > 0, fn ($w) => $w->where('grade', $grade))
            ->when($classId === 'none', fn ($w) => $w->doesntHave('schoolClasses'))
            ->when(is_int($classId) && $classId > 0, fn ($w) => $w->whereHas('schoolClasses', fn ($c) => $c->whereKey($classId)));

        // 受講生徒数で絞り込む（has('students', '>=', 21) …「受講生が21人以上いる授業」）
        if ($students !== '') {
            $this->whereStudentCount($query, $students);
        }

        // キーワードが、授業名・担当の教師の名前・クラス名のどれかに含まれる授業
        foreach ($keywords as $keyword) {
            $like = Like::contains($keyword); // 入力の % と _ は、その文字として探す
            $query->where(fn ($w) => $w
                ->whereRaw(Like::sql('name'), [$like])
                ->orWhereHas('teachers', fn ($t) => $t->whereRaw(Like::sql('name'), [$like]))
                ->orWhereHas('schoolClasses', fn ($c) => $c->whereRaw(Like::sql('name'), [$like])));
        }

        // 並び替え（何も指定がなければ時間割の順）
        [$sort, $direction] = $this->applySort($query, $request, $this->sortColumns(), 'schedule');

        $subjects = $query
            ->orderBySchedule() // 同じ値どうしは時間割の順 → 授業名の順
            ->orderBy('id')
            ->paginate(config('app.per_page'))
            ->withQueryString();

        // 何か1つでも絞り込んでいるか（「クリア」の表示に使う）
        $filtering = $q !== '' || $term !== '' || $period > 0 || $grade > 0 || $classId !== 0 || $students !== '';

        // Ajax（見出しを押した並び替え）のときは、一覧の表の部分だけを返す
        $view = $request->ajax() ? 'admin.subjects.partials.list' : 'admin.subjects.index';

        return response()
            ->view($view, [
                'year' => $year,
                'subjects' => $subjects,
                // 絞り込みの選択肢
                'terms' => $terms,                                                              // 期間（キー => 「4月1日 - 9月30日」「通年」）
                'maxPeriod' => $maxPeriod,                                                      // 時限（1〜最後の時限）
                'maxGrade' => $maxGrade,                                                        // 学年（1〜いちばん長い学科の年数）
                'classes' => $year->schoolClasses()->orderBy('grade')->orderBy('name')->get(), // クラス（その年度のクラスだけ）
                'studentRanges' => self::STUDENT_RANGES,                                        // 受講生徒数
                ...compact('q', 'term', 'period', 'grade', 'classId', 'students', 'filtering', 'sort', 'direction'),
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

        return view('admin.subjects.form', $this->formData($year, new Subject(['grade' => 1])));
    }

    public function store(Request $request): RedirectResponse
    {
        $year = $this->yearOrFail($request);
        $this->ensureEditable($year);
        [$data, $schedules, $teacherIds, $classIds, $students] = $this->validated($request, $year);

        [$subject, $counts] = DB::transaction(function () use ($year, $data, $schedules, $teacherIds, $classIds, $students) {
            $subject = $year->subjects()->create($data);
            $subject->teachers()->sync($teacherIds);
            $this->saveSchedules($subject, $schedules);

            return [$subject, $this->saveStudents($subject, $classIds, $students)];
        });

        return redirect()->route('admin.subjects.index', ['year' => $year->year])
            ->with('status', "「{$subject->name}（{$subject->schedule_label}）」を追加しました。".$this->studentsMessage($counts));
    }

    // 編集画面（読み取り専用の年度の授業なら、見るだけの画面になる）
    public function edit(Subject $subject): View
    {
        return view('admin.subjects.form', $this->formData($subject->academicYear, $subject));
    }

    public function show(Subject $subject): View
    {
        return view('admin.subjects.show', compact('subject'));
    }

    public function update(Request $request, Subject $subject): RedirectResponse
    {
        $year = $subject->academicYear;
        $this->ensureEditable($year);
        [$data, $schedules, $teacherIds, $classIds, $students] = $this->validated($request, $year);

        $counts = DB::transaction(function () use ($subject, $data, $schedules, $teacherIds, $classIds, $students) {
            $subject->update($data);
            $subject->teachers()->sync($teacherIds); // 担当教師（一覧にない教師は外れる）
            // 曜日・時限は、いったん全部消して作り直す（出席記録は「授業・日付・時限」で残っているので消えない）
            // 教室と担当教師の行（subject_schedule_rooms）は、外部キー制約で一緒に消える
            SubjectSchedule::where('subject_id', $subject->id)->delete();
            $this->saveSchedules($subject, $schedules);

            return $this->saveStudents($subject, $classIds, $students);
        });

        return redirect()->route('admin.subjects.index', ['year' => $year->year])
            ->with('status', '保存しました。'.$this->studentsMessage($counts));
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
    /** @param array<int, array{day_of_week: int, period_start: int, period_end: int, rooms: array<int, array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>}> $schedules */
    private function saveSchedules(Subject $subject, array $schedules): void
    {
        foreach ($schedules as $schedule) {
            $subject->schedules()
                ->create(Arr::except($schedule, 'rooms'))
                ->rooms()
                ->createMany($schedule['rooms']);
        }
    }

    // 授業を受けるクラスを保存して、そのクラスの生徒を受講生にそろえる。新しく受講生になった人数を返す
    //   ・選んだクラスに在籍している生徒は、全員この授業の受講生にする（すでに受講生の生徒はそのまま）
    //   ・外したクラスの生徒は、受講生からも外す（出席記録は消えない）
    //   ・クラスを選んでいない授業は何も変えない（受講生は「生徒」の画面で1人ずつ設定する）
    /** @param array<int, int> $classIds */
    private function syncClasses(Subject $subject, array $classIds): int
    {
        $changes = $subject->schoolClasses()->sync($classIds);

        // クラスは年度ごとに別の行なので、クラスの在籍 ＝ その年度の、そのクラスの生徒
        if ($changes['detached'] !== []) {
            $subject->students()->detach(Enrollment::whereIn('school_class_id', $changes['detached'])->pluck('student_id'));
        }
        $added = $subject->students()->syncWithoutDetaching(Enrollment::whereIn('school_class_id', $classIds)->pluck('student_id'));

        return count($added['attached']);
    }

    // 受講生と、受講生ごとの教室を保存する。[受講生になった人数, 受講生から外れた人数] を返す
    //   $students が null … 「生徒入力」の欄がない保存（いままでどおり、選んだクラスの生徒を受講生にそろえる。syncClasses()）
    //   そうでなければ … 「生徒入力」の表のとおりにする（表でチェックした生徒だけが受講生。クラスの生徒でも、チェックを外せば受講生にしない）
    //                    受講生ごとの教室は、この授業の分を全部消してから入れ直す（外れた生徒・選ばなくなった曜日の分も消える）
    /**
     * @param  array<int, int>  $classIds
     * @param  array{ids: array<int, int>, rooms: list<array{student_id: int, day_of_week: int, classroom_id: int}>}|null  $students
     * @return array{0: int, 1: int}
     */
    private function saveStudents(Subject $subject, array $classIds, ?array $students): array
    {
        if ($students === null) {
            return [$this->syncClasses($subject, $classIds), 0];
        }

        $subject->schoolClasses()->sync($classIds);
        $changes = $subject->students()->sync($students['ids']);

        DB::table(self::STUDENT_ROOMS)->where('subject_id', $subject->id)->delete();
        foreach (array_chunk($students['rooms'], 500) as $chunk) {
            DB::table(self::STUDENT_ROOMS)->insert(array_map(static fn (array $row): array => $row + ['subject_id' => $subject->id], $chunk));
        }

        return [count($changes['attached']), count($changes['detached'])];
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

    // フォーム画面に渡すデータ（授業と、教師・クラス・教室の選択肢）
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
            // ---- ここから下は JavaScript に渡す（@json） ----
            'teacherOptions' => $teachers->map->only(['id', 'name', 'login_id'])->values(),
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
        ];
    }

    // 「生徒入力」の検索の候補：その年度に在籍している生徒と、いまの受講生（クラス名の順 → 学籍番号の順。クラス未定は最後）
    //   class_id … その年度のクラス（クラス未定なら null）。クラスを選んだときに、そのクラスの生徒を表に入れるのに使う
    /** @return array<int, array{id: int, name: string, furigana: string, number: string, class_id: int|null, class: string}> */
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
                $class = $student->enrollments->first()?->schoolClass;

                return [
                    'id' => $student->id,
                    'name' => $student->name,
                    'furigana' => $student->furigana,
                    'number' => $student->student_number,
                    'class_id' => $class?->id,
                    'class' => $class->name ?? '',
                ];
            })
            ->sortBy(fn (array $student) => [$student['class'] === '' ? "\u{FFFF}" : $student['class'], $student['number']])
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
            foreach (DB::table(self::STUDENT_ROOMS)->where('subject_id', $subject->id)->get() as $row) {
                $rooms[(int) $row->student_id][(int) $row->day_of_week] = (int) $row->classroom_id;
            }
        }

        return $rooms;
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
                    $rooms[(int) $day][] = $this->roomRow(Arr::wrap($room));
                }
            }
        } elseif ($subject->exists) {
            foreach ($subject->schedules()->with('rooms')->get() as $schedule) {
                $rooms[$schedule->day_of_week] = $schedule->rooms
                    ->map(fn ($room) => $this->roomRow($room->only(['school_class_id', 'classroom_id', 'teacher_id'])))
                    ->all();
            }
        }

        return $rooms;
    }

    // 1行分の値を、数字（選んでいなければ null）にそろえる
    /**
     * @param  array<mixed>  $room
     * @return array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}
     */
    private function roomRow(array $room): array
    {
        $id = fn (string $key) => is_numeric($room[$key] ?? null) ? (int) $room[$key] : null;

        return ['school_class_id' => $id('school_class_id'), 'classroom_id' => $id('classroom_id'), 'teacher_id' => $id('teacher_id')];
    }

    // [授業の項目, 曜日・時限（と教室・担当教師の行）の配列, 担当教師IDの配列, クラスIDの配列, 受講生（なければ null）] を返す
    //   受講生 … 「生徒入力」の欄から送られてきたときだけ（students_listed）。[ids => 生徒IDの配列, rooms => 受講生ごとの教室の行]
    /** @return array{array<mixed>, array<int, array{day_of_week: int, period_start: int, period_end: int, rooms: array<int, array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>}>, array<int, int>, array<int, int>, array{ids: array<int, int>, rooms: list<array{student_id: int, day_of_week: int, classroom_id: int}>}|null} */
    private function validated(Request $request, AcademicYear $year): array
    {
        $max = Subject::maxPeriod();
        $maxGrade = Department::maxYears();
        // 授業の期間は、その年度の中だけ（空なら、年度の間ずっと）
        $first = $year->start_date->toDateString();
        $last = $year->end_date->toDateString();

        // 画面で選んだ担当教師・クラス（下の「教室と担当教師」の行は、この中からしか選べない）
        $pickedTeacherIds = $this->numericIds($request->input('teacher_ids'));
        $pickedClassIds = $this->numericIds($request->input('class_ids'));

        $rules = [
            'name' => ['required', 'string', 'max:100'],
            'grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            // チェックした曜日（1つ以上）
            'days' => ['sometimes', 'array'],
            'days.*' => ['integer', 'distinct', Rule::in(array_keys(Subject::DAYS))],
            'start_date' => ['nullable', 'date', "after_or_equal:{$first}", "before_or_equal:{$last}"],
            // 終了日は開始日と同じか、それより後
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date', "after_or_equal:{$first}", "before_or_equal:{$last}"],
            // 担当教師（0人でもよい。複数可）
            'teacher_ids' => ['nullable', 'array'],
            'teacher_ids.*' => ['integer', 'distinct', 'exists:teachers,id'],
            // クラス（0個でもよい。複数可）。その授業の年度のクラスだけ
            'class_ids' => ['nullable', 'array'],
            'class_ids.*' => ['integer', 'distinct', Rule::exists('school_classes', 'id')->where('academic_year_id', $year->id)],
            // 受講生（0人でもよい）。exists は配列のまま調べる（何百人いても SQL 1回）
            'student_ids' => ['nullable', 'array', 'exists:students,id'],
            'student_ids.*' => ['integer', 'distinct'],
            // 受講生ごとの教室（生徒ID => 曜日 => 教室ID）。中身は下の studentRoomRows() で確かめる
            'student_rooms' => ['nullable', 'array'],
        ];
        $attributes = [
            'name' => '授業名',
            'grade' => '学年',
            'days' => '曜日',
            'start_date' => '開始日',
            'end_date' => '終了日',
            'teacher_ids' => '担当教師',
            'teacher_ids.*' => '担当教師',
            'class_ids' => 'クラス',
            'class_ids.*' => 'クラス',
            'student_ids' => '受講生',
            'student_ids.*' => '受講生',
            'student_rooms' => '受講生の教室',
        ];

        // チェックした曜日の時限・教室・担当教師だけをチェックする（チェックしていない曜日の分は使わない）
        $checkedDays = array_map('intval', array_filter((array) $request->input('days'), 'is_numeric'));
        foreach (Subject::DAYS as $day => $label) {
            if (in_array($day, $checkedDays, true)) {
                $rules["schedules.$day.period_start"] = ['required', 'integer', "between:1,$max"];
                $rules["schedules.$day.period_end"] = ['required', 'integer', "between:1,$max", "gte:schedules.$day.period_start"];
                // 教室と担当教師の行（0行でもよい。「未設定」なら空 → null）
                $rules["schedules.$day.rooms"] = ['nullable', 'array', 'max:50'];
                $rules["schedules.$day.rooms.*.school_class_id"] = ['nullable', 'integer', Rule::in($pickedClassIds)];
                $rules["schedules.$day.rooms.*.classroom_id"] = ['nullable', 'integer', 'exists:classrooms,id'];
                $rules["schedules.$day.rooms.*.teacher_id"] = ['nullable', 'integer', Rule::in($pickedTeacherIds)];
            }
            $attributes["schedules.$day.period_start"] = "{$label}曜日の開始時限";
            $attributes["schedules.$day.period_end"] = "{$label}曜日の終了時限";
            $attributes["schedules.$day.rooms"] = "{$label}曜日の教室と担当教師";
            $attributes["schedules.$day.rooms.*.school_class_id"] = "{$label}曜日のクラス";
            $attributes["schedules.$day.rooms.*.classroom_id"] = "{$label}曜日の教室";
            $attributes["schedules.$day.rooms.*.teacher_id"] = "{$label}曜日の担当教師";
        }

        $range = $year->start_date->format('Y/m/d').'～'.$year->end_date->format('Y/m/d');
        $data = $request->validate($rules, [
            'start_date.after_or_equal' => "開始日は、{$year->label}（{$range}）の中から選んでください。",
            'start_date.before_or_equal' => "開始日は、{$year->label}（{$range}）の中から選んでください。",
            'end_date.before_or_equal' => "終了日は、{$year->label}（{$range}）の中から選んでください。",
            'schedules.*.rooms.*.school_class_id.in' => ':attributeは、上の「クラス」で選んだクラスにしてください。',
            'schedules.*.rooms.*.teacher_id.in' => ':attributeは、上の「担当教師」で選んだ教師から選んでください。',
        ], $attributes);

        // クラス・担当教師のID（1つも選んでいなければ空の配列 → sync() で全部外れる）
        $teacherIds = array_map('intval', (array) ($data['teacher_ids'] ?? []));
        $classIds = array_map('intval', (array) ($data['class_ids'] ?? []));

        $schedules = collect(Arr::array($data, 'days', [])) // Arr::array … 配列として取り出す（配列でなければ例外）
            ->map(fn ($day) => [
                'day_of_week' => (int) $day,
                'period_start' => (int) $data['schedules'][$day]['period_start'],
                'period_end' => (int) $data['schedules'][$day]['period_end'],
                'rooms' => $this->roomRows(Arr::wrap($data['schedules'][$day]['rooms'] ?? []), $classIds),
            ])
            ->sortBy('day_of_week')
            ->values()
            ->all();

        // 受講生（「生徒入力」の欄がない画面から送られたときは null。受講生は、いままでどおりクラスで決める）
        $students = null;
        if ($request->boolean('students_listed')) {
            $studentIds = array_values(array_unique(array_map('intval', (array) ($data['student_ids'] ?? []))));
            $students = [
                'ids' => $studentIds,
                'rooms' => $this->studentRoomRows(Arr::wrap($data['student_rooms'] ?? []), $studentIds, $schedules),
            ];
        }

        return [Arr::only($data, ['name', 'grade', 'start_date', 'end_date']), $schedules, $teacherIds, $classIds, $students];
    }

    // 受講生ごとの教室を、保存する行にそろえる
    //   受講生（チェックした生徒）で、授業がある曜日で、その曜日の「教室と担当教師」の行にある教室だけを残す
    //   それ以外（「指定なし」・時間割入力で消した教室・チェックを外した生徒）は保存しない（画面では選べないので、エラーにはしない）
    /**
     * @param  array<mixed>  $input  生徒ID => 曜日 => 教室ID
     * @param  array<int, int>  $studentIds
     * @param  array<int, array{day_of_week: int, period_start: int, period_end: int, rooms: array<int, array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>}>  $schedules
     * @return list<array{student_id: int, day_of_week: int, classroom_id: int}>
     */
    private function studentRoomRows(array $input, array $studentIds, array $schedules): array
    {
        // 曜日 => その曜日に選べる教室ID
        $roomsByDay = [];
        foreach ($schedules as $schedule) {
            $roomsByDay[$schedule['day_of_week']] = array_values(array_filter(array_column($schedule['rooms'], 'classroom_id')));
        }

        $rows = [];
        foreach ($input as $studentId => $days) {
            if (! is_numeric($studentId) || ! in_array((int) $studentId, $studentIds, true) || ! is_array($days)) {
                continue;
            }
            foreach ($days as $day => $classroomId) {
                if (is_numeric($day) && is_numeric($classroomId) && in_array((int) $classroomId, $roomsByDay[(int) $day] ?? [], true)) {
                    $rows[] = ['student_id' => (int) $studentId, 'day_of_week' => (int) $day, 'classroom_id' => (int) $classroomId];
                }
            }
        }

        return $rows;
    }

    // 1つの曜日の「教室と担当教師」の行を、保存する形にそろえる
    //   ・クラスの行 … 選んだクラスごとに必ず1行（教室・教師が未設定でも保存する。「未設定にした」ことを覚えておくため）
    //   ・教室だけの行 … 教室か教師のどちらかを選んである行だけ（何も選んでいない行は保存しない）
    /**
     * @param  array<mixed>  $rows
     * @param  array<int, int>  $classIds
     * @return array<int, array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>
     */
    private function roomRows(array $rows, array $classIds): array
    {
        $rows = collect($rows)->map(fn ($row) => $this->roomRow(Arr::wrap($row)));

        $classRows = collect($classIds)->map(fn (int $classId) => $rows->firstWhere('school_class_id', $classId)
            ?? ['school_class_id' => $classId, 'classroom_id' => null, 'teacher_id' => null]);
        $roomRows = $rows->filter(fn (array $row) => $row['school_class_id'] === null
            && ($row['classroom_id'] !== null || $row['teacher_id'] !== null));

        return $classRows->concat($roomRows)->values()->all();
    }

    // 送られてきた ID の配列から、数字だけを取り出す（URL やフォームをいじって文字や配列が送られてきても落ちないように）
    /** @return array<int, int> */
    private function numericIds(mixed $input): array
    {
        return array_values(array_map('intval', array_filter(Arr::wrap($input), 'is_numeric')));
    }
}