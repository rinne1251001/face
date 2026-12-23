<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Concerns\ResolvesStudentYear;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Requests\Concerns\ReadsIds;
use App\Http\Requests\Concerns\ReadsOpenedSubjects;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Student;
use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Psr\Clock\ClockInterface;

// 生徒の登録・編集（Admin\StudentController の store・update）。編集のときは、ルートの {student}
//   年度 … 登録は ?year= の年度（なければ今年度。見つからなければ 404）。編集は生徒の画面の年度（ResolvesStudentYear）
//   読み取り専用の年度なら、入力のチェックの前に 403。編集で、その年度に在籍していない生徒なら 404（以前のコントローラーと同じ順）
//   生徒の項目（students）と、その年度の在籍（enrollments：学科・学年・クラス・出席番号）に分けて返す
class StudentRequest extends FormRequest
{
    use ReadsIds;            // validatedIds()
    use ReadsOpenedSubjects; // openedSubjects()（画面を開いたときの、受講する授業）
    use ResolvesStudentYear; // yearOfStudent()・enrollmentOrFail()
    use UsesAcademicYear;    // yearOrFail()・ensureEditable()

    private ?AcademicYear $resolvedYear = null;

    private ?Enrollment $resolvedEnrollment = null;

    public function authorize(): bool
    {
        $this->ensureEditable($this->year()); // 管理者かは、ルートの auth:admin で確かめ済み
        $this->enrollment();                  // 編集で、その年度に在籍していなければ 404

        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $year = $this->year();
        $maxGrade = Department::maxYears($this->integer('department_id'));
        $classId = $this->integer('school_class_id'); // 未定なら 0

        return [
            'name' => ['required', 'string', 'max:100'],
            'furigana' => ['required', 'string', 'max:300', 'regex:/^[ァ-ヶー  ]+$/u'],
            'student_number' => ['required', 'string', 'max:'.Student::NUMBER_MAX, Rule::unique('students')->ignore($this->editing())],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            // クラスは未定でもよい。選ぶなら、この年度のクラスだけ
            'school_class_id' => ['nullable', 'integer', Rule::exists('school_classes', 'id')->where('academic_year_id', $year->id)],
            // 出席番号も未定でもよい。入れるなら、同じクラスの中で重複しない（クラスが未定なら入れられない）
            'attend_number' => [
                'nullable', 'string', 'regex:/^[1-9][0-9]{0,2}$/', // 1〜999 の数字（「09」と「9」が別の番号にならないように、先頭の 0 は不可）
                Rule::prohibitedIf($classId === 0),
                Rule::unique('enrollments')->where('school_class_id', $classId)->ignore($this->enrollment()),
            ],
            'subject_ids' => ['nullable', 'array'], // 授業がまだ決まっていない時期もあるので、空でも可
            'subject_ids.*' => ['integer', 'distinct', Rule::exists('subjects', 'id')->where('academic_year_id', $year->id)],
            // 受講する授業ごとの教室（授業ID => 曜日 => 教室ID）。中身は保存するときに SyncStudentSubjects で確かめる
            'subject_rooms' => ['nullable', 'array'],
            // クラスを替えたとき：新しいクラスになった日（空なら年度の最初から）。この年度の中で、今日まで
            'class_since' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$year->start_date->toDateString(), 'before_or_equal:'.min(CarbonImmutable::instance($this->container->make(ClockInterface::class)->now())->toDateString(), $year->end_date->toDateString())],
            ...$this->openedSubjectsRules($this->editing() !== null),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'furigana.regex' => 'フリガナは全角カタカナで入力してください。',
            'grade.between' => '学年は、学科の修業年限（:max年）までで選んでください。',
            'attend_number.prohibited' => '出席番号は、クラスを選んでから入力してください。',
            'attend_number.regex' => '出席番号は、1〜999 の数字で入力してください。',
            'attend_number.unique' => 'このクラスには、出席番号「:input」の生徒が既にいます。',
            'class_since.after_or_equal' => "このクラスになった日は、{$this->year()->label}の中で、今日までの日付を入れてください。",
            'class_since.before_or_equal' => "このクラスになった日は、{$this->year()->label}の中で、今日までの日付を入れてください。",
            ...$this->openedSubjectsMessages(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'furigana' => 'フリガナ',
            'department_id' => '学科',
            'grade' => '学年',
            'school_class_id' => 'クラス',
            'attend_number' => '出席番号',
            'class_since' => 'このクラスになった日',
            'subject_ids' => '受講する授業',
            'subject_ids.*' => '受講する授業',
            'subject_rooms' => '受講する授業の教室',
        ];
    }

    // 生徒の画面の年度（登録は ?year= の年度、編集は ResolvesStudentYear::yearOfStudent()）
    public function year(): AcademicYear
    {
        if ($this->resolvedYear !== null) {
            return $this->resolvedYear;
        }
        $student = $this->editing();

        return $this->resolvedYear = $student !== null ? $this->yearOfStudent($this, $student) : $this->yearOrFail($this);
    }

    // 編集する在籍（登録のときは null。編集で、その年度に在籍していなければ 404）
    public function enrollment(): ?Enrollment
    {
        $student = $this->editing();
        if ($student === null) {
            return null;
        }

        return $this->resolvedEnrollment ??= $this->enrollmentOrFail($student, $this->year());
    }

    /**
     * 生徒の項目（students の列）
     *   is_active … 照合の対象にするか（チェックを外すと送られてこないので false）
     *
     * @return array<string, mixed>
     */
    public function toStudentAttributes(): array
    {
        return $this->safe(['name', 'furigana', 'student_number']) + ['is_active' => $this->boolean('is_active')];
    }

    /**
     * この年度の在籍（enrollments の列）。学科・学年・クラス・出席番号は年度ごとに記録する（転科したら、その年度の学科を変える）
     *
     * @return array{department_id: mixed, grade: mixed, school_class_id: mixed, attend_number: mixed}
     */
    public function toEnrollmentAttributes(): array
    {
        return [
            'department_id' => $this->safe()->input('department_id'),
            'grade' => $this->safe()->input('grade'),
            'school_class_id' => $this->safe()->input('school_class_id'),
            'attend_number' => $this->safe()->input('attend_number'),
        ];
    }

    // 新しいクラスになった日（空・年度の最初の日なら TakingPeriod::FROM_START。送られてこなければ null … ChangeClass が決める）
    public function classSince(): ?string
    {
        if (! $this->has('class_since')) {
            return null;
        }
        $day = $this->string('class_since')->toString();

        return $day > $this->year()->start_date->toDateString() ? $day : TakingPeriod::FROM_START;
    }

    /** @return list<int> 受講する授業（1つも選んでいなければ空） */
    public function subjectIds(): array
    {
        return $this->validatedIds('subject_ids');
    }

    /**
     * 受講する授業ごとの教室（授業ID => 曜日 => 教室ID）
     *   教室の列がある画面（subject_rooms_listed）からの保存のときだけ。それ以外は null（教室は入れ直さない）
     *
     * @return array<mixed>|null
     */
    public function subjectRooms(): ?array
    {
        return $this->boolean('subject_rooms_listed') ? Arr::wrap($this->safe()->input('subject_rooms')) : null;
    }

    private function editing(): ?Student
    {
        $student = $this->route('student');

        return $student instanceof Student ? $student : null;
    }
}
