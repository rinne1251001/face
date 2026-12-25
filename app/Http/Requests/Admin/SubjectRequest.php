<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Actions\Subjects\ChangeTimetable;
use App\Actions\Subjects\OpenedSubject;
use App\Actions\Subjects\SubjectInput;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Requests\Concerns\RequiresFormEnd;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Subject;
use App\Services\TakingPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

// 授業の登録・編集（Admin\SubjectController の store・update）。編集のときは、ルートの {subject}
//   年度 … 登録は ?year= の年度（なければ今年度。見つからなければ 404）、編集はその授業の年度
//   読み取り専用の年度なら、入力のチェックの前に 403（以前のコントローラーと同じ順）
//   受講生が多い授業だと項目が1000個を超えることがあるので、最後まで届いていなければ、チェックする前に断る（RequiresFormEnd）
//   チェックを通った値は toInput() で、保存する形（SubjectInput）にそろえる
class SubjectRequest extends FormRequest
{
    use RequiresFormEnd; // フォームの最後の印（form_end）がなければ、保存しない
    use UsesAcademicYear; // yearOrFail()・ensureEditable()

    private ?AcademicYear $resolvedYear = null;

    public function authorize(): bool
    {
        $this->ensureEditable($this->year()); // 管理者かは、ルートの auth:admin で確かめ済み

        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $year = $this->year();
        $max = Subject::maxPeriod();
        $maxGrade = Department::maxYears();
        // 授業の期間は、その年度の中だけ（空なら、年度の間ずっと）
        $first = $year->start_date->toDateString();
        $last = $year->end_date->toDateString();

        // 画面で選んだ担当教師・クラス（下の「教室と担当教師」の行は、この中からしか選べない）
        $pickedTeacherIds = self::numericIds($this->input('teacher_ids'));
        $pickedClassIds = self::numericIds($this->input('class_ids'));

        $rules = [
            'name' => ['required', 'string', 'max:100'],
            'grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            // 「教室と担当教師」を、選んだクラスごとに決めるか（「クラスごとの時間割にする」。チェックしなければ 0 が送られてくる）
            'rooms_by_class' => ['nullable', 'boolean'],
            // チェックした曜日（1つ以上）
            'days' => ['sometimes', 'array'],
            'days.*' => ['integer', 'distinct', Rule::in(array_keys(Subject::DAYS))],
            'start_date' => ['nullable', 'date', "after_or_equal:{$first}", "before_or_equal:{$last}"],
            // 終了日は開始日と同じか、それより後
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date', "after_or_equal:{$first}", "before_or_equal:{$last}"],
            // 曜日・時限を変えたとき：新しい時間割になる日（空なら年度の最初から）。この年度の中で、明日まで（ChangeTimetable::latestDay()）
            'schedule_since' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$first}", 'before_or_equal:'.$this->container->make(ChangeTimetable::class)->latestDay($year)],
            // 担当教師（0人でもよい。複数可）
            'teacher_ids' => ['nullable', 'array'],
            'teacher_ids.*' => ['integer', 'distinct', 'exists:teachers,id'],
            // クラス（0個でもよい。複数可）。その授業の年度のクラスだけ
            'class_ids' => ['nullable', 'array'],
            'class_ids.*' => ['integer', 'distinct', Rule::exists('school_classes', 'id')->where('academic_year_id', $year->id)],
            // 受講生（0人でもよい）。その授業の年度に在籍している生徒だけ（卒業生・前の年度だけの生徒は受講生にしない）
            //   exists は配列のまま調べる（何百人いても SQL 1回。在籍は生徒・年度ごとに1行なので、数えた数と人数を比べられる）
            'student_ids' => ['nullable', 'array', Rule::exists('enrollments', 'student_id')->where('academic_year_id', $year->id)],
            'student_ids.*' => ['integer', 'distinct'],
            // 受講生ごとの教室（生徒ID => 曜日 => 教室ID）。中身は下の studentRoomRows() で確かめる
            'student_rooms' => ['nullable', 'array'],
            // 受講を始める日（生徒ID => 日付。空なら年度の最初から）。その授業の年度の中だけ
            'student_starts' => ['nullable', 'array'],
            'student_starts.*' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$first}", "before_or_equal:{$last}"],
            // 画面を開いたときの受講生（JSON の [生徒ID, …]）。これを送ってこないのは、更新する前に開いた古い画面
            'students_before' => ['required_with:students_listed', 'nullable', 'json'],
            // 画面を開いたときの、クラスと、教室と担当教師の行・受講生ごとの教室（JSON。OpenedSubject）。編集のときだけ使う
            'schedules_before' => [Rule::requiredIf($this->route('subject') instanceof Subject && $this->boolean('students_listed')), 'nullable', 'json'],
            // 外した生徒は、最初から受講していなかったことにする（登録の間違い）
            'students_never' => ['nullable', 'boolean'],
        ];

        // チェックした曜日の時限・教室・担当教師だけをチェックする（チェックしていない曜日の分は使わない）
        foreach ($this->checkedDays() as $day) {
            $rules["schedules.$day.period_start"] = ['required', 'integer', "between:1,$max"];
            $rules["schedules.$day.period_end"] = ['required', 'integer', "between:1,$max", "gte:schedules.$day.period_start"];
            // 教室と担当教師の行（0行でもよい。「未設定」なら空 → null）
            $rules["schedules.$day.rooms"] = ['nullable', 'array', 'max:50'];
            $rules["schedules.$day.rooms.*.school_class_id"] = ['nullable', 'integer', Rule::in($pickedClassIds)];
            $rules["schedules.$day.rooms.*.classroom_id"] = ['nullable', 'integer', 'exists:classrooms,id'];
            $rules["schedules.$day.rooms.*.teacher_id"] = ['nullable', 'integer', Rule::in($pickedTeacherIds)];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $year = $this->year();
        $range = $year->start_date->format('Y/m/d').'～'.$year->end_date->format('Y/m/d');

        return [
            'start_date.after_or_equal' => "開始日は、{$year->label}（{$range}）の中から選んでください。",
            'start_date.before_or_equal' => "開始日は、{$year->label}（{$range}）の中から選んでください。",
            'end_date.before_or_equal' => "終了日は、{$year->label}（{$range}）の中から選んでください。",
            'schedule_since.date_format' => 'この時間割になる日は、日付を入れてください。',
            'schedule_since.after_or_equal' => "この時間割になる日は、{$year->label}の中で、明日までの日付を入れてください。",
            'schedule_since.before_or_equal' => "この時間割になる日は、{$year->label}の中で、明日までの日付を入れてください。",
            'schedules.*.rooms.*.school_class_id.in' => ':attributeは、上の「クラス」で選んだクラスにしてください。',
            'schedules.*.rooms.*.teacher_id.in' => ':attributeは、上の「担当教師」で選んだ教師から選んでください。',
            'student_starts.*.date_format' => '受講の開始日は、日付を入れてください。',
            'student_starts.*.after_or_equal' => "受講の開始日は、{$year->label}（{$range}）の中から選んでください。",
            'student_starts.*.before_or_equal' => "受講の開始日は、{$year->label}（{$range}）の中から選んでください。",
            'students_before.required_with' => '画面が古いため、保存しませんでした。ページを再読み込みしてから、もう一度変更してください。',
            'schedules_before.required' => '画面が古いため、保存しませんでした。ページを再読み込みしてから、もう一度変更してください。',
            'student_ids.exists' => "受講生に、{$year->label}に在籍していない生徒がいます。「生徒入力」の表で、その生徒のチェックを外してください。",
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $attributes = [
            'name' => '授業名',
            'grade' => '学年',
            'rooms_by_class' => 'クラスごとの時間割',
            'days' => '曜日',
            'start_date' => '開始日',
            'end_date' => '終了日',
            'schedule_since' => 'この時間割になる日',
            'teacher_ids' => '担当教師',
            'teacher_ids.*' => '担当教師',
            'class_ids' => 'クラス',
            'class_ids.*' => 'クラス',
            'student_ids' => '受講生',
            'student_ids.*' => '受講生',
            'student_rooms' => '受講生の教室',
            'student_starts' => '受講の開始日',
            'student_starts.*' => '受講の開始日',
            'students_before' => '受講生',
        ];
        foreach (Subject::DAYS as $day => $label) {
            $attributes["schedules.$day.period_start"] = "{$label}曜日の開始時限";
            $attributes["schedules.$day.period_end"] = "{$label}曜日の終了時限";
            $attributes["schedules.$day.rooms"] = "{$label}曜日の教室と担当教師";
            $attributes["schedules.$day.rooms.*.school_class_id"] = "{$label}曜日のクラス";
            $attributes["schedules.$day.rooms.*.classroom_id"] = "{$label}曜日の教室";
            $attributes["schedules.$day.rooms.*.teacher_id"] = "{$label}曜日の担当教師";
        }

        return $attributes;
    }

    // 授業の年度（登録は ?year= の年度、編集はその授業の年度）
    public function year(): AcademicYear
    {
        if ($this->resolvedYear !== null) {
            return $this->resolvedYear;
        }
        $subject = $this->route('subject');

        return $this->resolvedYear = $subject instanceof Subject
            ? ($subject->academicYear ?? abort(404))
            : $this->yearOrFail($this);
    }

    // チェックを通った値を、保存する形（SubjectInput）にそろえる
    //   受講生 … 「生徒入力」の欄から送られてきたときだけ（students_listed）。中身は SubjectInput::$students
    public function toInput(): SubjectInput
    {
        $data = $this->safe();

        // クラス・担当教師のID（1つも選んでいなければ空の配列 → sync() で全部外れる）
        $teacherIds = self::numericIds($data->input('teacher_ids', []));
        $classIds = self::numericIds($data->input('class_ids', []));

        // クラスごとに決めるか。送ってこない画面（この項目がないころに開いた画面）なら、いまの設定のまま
        $subject = $this->route('subject');
        $roomsByClass = $this->has('rooms_by_class')
            ? $this->boolean('rooms_by_class')
            : (! $subject instanceof Subject || $subject->rooms_by_class);

        // 曜日・時限（チェックした曜日だけ。入力のチェックを通った値を、型の決まった取り出し方で読む）
        $schedules = [];
        foreach (self::numericIds($data->input('days', [])) as $day) {
            $schedules[] = [
                'day_of_week' => $day,
                'period_start' => $this->integer("schedules.{$day}.period_start"),
                'period_end' => $this->integer("schedules.{$day}.period_end"),
                'rooms' => self::roomRows(Arr::wrap($this->input("schedules.{$day}.rooms")), $roomsByClass ? $classIds : []),
            ];
        }
        usort($schedules, static fn (array $a, array $b): int => $a['day_of_week'] <=> $b['day_of_week']);

        // 受講生（「生徒入力」の欄がない画面から送られたときは null。受講生は、いままでどおりクラスで決める）
        $students = null;
        if ($this->boolean('students_listed')) {
            $studentIds = array_values(array_unique(self::numericIds($data->input('student_ids', []))));
            $students = [
                'ids' => $studentIds,
                'starts' => $this->studentStarts(Arr::wrap($data->input('student_starts')), $studentIds),
                'before' => self::numericIds(json_decode($this->string('students_before')->toString(), true)),
                'never' => $this->boolean('students_never'),
                'rooms' => self::studentRoomRows(Arr::wrap($data->input('student_rooms')), $studentIds, $schedules),
            ];
        }

        return new SubjectInput(
            attributes: [
                'name' => $this->string('name')->toString(),
                'grade' => $this->integer('grade'),
                'rooms_by_class' => $roomsByClass,
                'start_date' => $this->filled('start_date') ? $this->string('start_date')->toString() : null,
                'end_date' => $this->filled('end_date') ? $this->string('end_date')->toString() : null,
            ],
            schedules: $schedules,
            teacherIds: $teacherIds,
            classIds: $classIds,
            students: $students,
            scheduleSince: $this->scheduleSince(),
        );
    }

    // 新しい時間割になる日（空・年度の最初の日なら TakingPeriod::FROM_START。送られてこなければ null … ChangeTimetable が決める）
    private function scheduleSince(): ?string
    {
        if (! $this->has('schedule_since')) {
            return null;
        }
        $day = $this->string('schedule_since')->toString();

        return $day > $this->year()->start_date->toDateString() ? $day : TakingPeriod::FROM_START;
    }

    // 画面を開いたときの、クラス・教室と担当教師の行・受講生ごとの教室（送られてこなければ null … 送られてきたとおりに保存する）
    public function opened(): ?OpenedSubject
    {
        return $this->filled('schedules_before') ? OpenedSubject::fromJson($this->string('schedules_before')->toString()) : null;
    }

    /** @return list<int> チェックした曜日（数字でない値は除く） */
    private function checkedDays(): array
    {
        $days = array_map('intval', array_filter((array) $this->input('days'), 'is_numeric'));

        return array_values(array_filter(array_keys(Subject::DAYS), static fn (int $day): bool => in_array($day, $days, true)));
    }

    /**
     * 受講を始める日を、保存する値にそろえる（空・年度の最初の日なら FROM_START。送られてこなかった生徒は入れない → ChangeTaking が決める）
     *
     * @param  array<mixed>  $input  生徒ID => 日付
     * @param  list<int>  $studentIds
     * @return array<int, string>
     */
    private function studentStarts(array $input, array $studentIds): array
    {
        $first = $this->year()->start_date->toDateString();
        $enrolled = array_fill_keys($studentIds, true);

        $starts = [];
        foreach ($input as $studentId => $day) {
            if (is_numeric($studentId) && isset($enrolled[(int) $studentId])) {
                $starts[(int) $studentId] = is_string($day) && $day > $first ? $day : TakingPeriod::FROM_START;
            }
        }

        return $starts;
    }

    // 受講生ごとの教室を、保存する行にそろえる
    //   受講生（チェックした生徒）で、授業がある曜日で、その曜日の「教室と担当教師」の行にある教室だけを残す
    //   それ以外（「指定なし」・時間割入力で消した教室・チェックを外した生徒）は保存しない（画面では選べないので、エラーにはしない）
    /**
     * @param  array<mixed>  $input  生徒ID => 曜日 => 教室ID
     * @param  list<int>  $studentIds
     * @param  list<array{day_of_week: int, period_start: int, period_end: int, rooms: list<array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>}>  $schedules
     * @return list<array{student_id: int, day_of_week: int, classroom_id: int}>
     */
    private static function studentRoomRows(array $input, array $studentIds, array $schedules): array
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
    //   ・クラスの行 … 選んだクラスごとに必ず1行（クラスごとに決めない授業なら $classIds が空なので、作らない。教室・教師が未設定でも保存する。「未設定にした」ことを覚えておくため）
    //   ・教室だけの行 … 教室か教師のどちらかを選んである行だけ（何も選んでいない行は保存しない）
    /**
     * @param  array<mixed>  $rows
     * @param  list<int>  $classIds
     * @return list<array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}>
     */
    private static function roomRows(array $rows, array $classIds): array
    {
        $rows = collect($rows)->map(fn ($row) => SubjectInput::roomRow(Arr::wrap($row)));

        $classRows = collect($classIds)->map(fn (int $classId) => $rows->firstWhere('school_class_id', $classId)
            ?? ['school_class_id' => $classId, 'classroom_id' => null, 'teacher_id' => null]);
        $roomRows = $rows->filter(fn (array $row) => $row['school_class_id'] === null
            && ($row['classroom_id'] !== null || $row['teacher_id'] !== null));

        return array_values($classRows->concat($roomRows)->all());
    }

    // 送られてきた ID の配列から、数字だけを取り出す（URL やフォームをいじって文字や配列が送られてきても落ちないように）
    /** @return list<int> */
    private static function numericIds(mixed $input): array
    {
        return array_values(array_map('intval', array_filter(Arr::wrap($input), 'is_numeric')));
    }
}
