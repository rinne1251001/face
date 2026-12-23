<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Requests\Concerns\ReadsIds;
use App\Http\Requests\Concerns\ReadsOpenedSubjects;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\SchoolClass;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

// クラスの登録・編集（Admin\SchoolClassController の store・update）。編集のときは、ルートの {schoolClass}
//   年度 … 登録は ?year= の年度（なければ今年度。見つからなければ 404）、編集はそのクラスの年度
//   読み取り専用の年度なら、入力のチェックの前に 403（以前のコントローラーと同じ順）
class SchoolClassRequest extends FormRequest
{
    use ReadsIds; // validatedIds()
    use ReadsOpenedSubjects; // openedSubjects()（画面を開いたときの、受講する授業）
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
        $maxGrade = Department::maxYears();

        return [
            // 同じ年度の中で、クラス名が重複しないように（年度が違えば同じ名前でもよい）
            'name' => ['required', 'string', 'max:50',
                Rule::unique('school_classes')->where('academic_year_id', $year->id)->ignore($this->editing())],
            'grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            // ホームルームの教室（「未設定」を選ぶと空 → null で保存される）
            'classroom_id' => ['nullable', 'integer', 'exists:classrooms,id'],
            // 担任（0人でもよい。何人でも）。1つもチェックしなければ送られてこない
            'teacher_ids' => ['nullable', 'array'],
            'teacher_ids.*' => ['integer', 'distinct', 'exists:teachers,id'],
            // 受講する授業（0個でもよい）。クラスの年度の授業だけ。チェックを外した授業は外れる（Roster\SyncClassSubjects）
            'subject_ids' => ['nullable', 'array'],
            'subject_ids.*' => ['integer', 'distinct', Rule::exists('subjects', 'id')->where('academic_year_id', $year->id)],
            // 受講する授業ごとの教室（授業ID => 曜日 => 教室ID）。曜日ごとの、このクラスの行の教室。空は「指定なし」
            'subject_rooms' => ['nullable', 'array'],
            'subject_rooms.*' => ['array'],
            'subject_rooms.*.*' => ['nullable', 'integer', 'exists:classrooms,id'],
            ...$this->openedSubjectsRules($this->editing() !== null),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.unique' => "{$this->year()->label}には、「:input」というクラスが既にあります。",
            ...$this->openedSubjectsMessages(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'クラス名',
            'grade' => '学年',
            'classroom_id' => 'ホームルームの教室',
            'teacher_ids' => '担任',
            'teacher_ids.*' => '担任',
            'subject_ids' => '受講する授業',
            'subject_ids.*' => '受講する授業',
            'subject_rooms' => '受講する授業の教室',
            'subject_rooms.*' => '受講する授業の教室',
            'subject_rooms.*.*' => '受講する授業の教室',
        ];
    }

    // クラスの年度（登録は ?year= の年度、編集はそのクラスの年度）
    public function year(): AcademicYear
    {
        if ($this->resolvedYear !== null) {
            return $this->resolvedYear;
        }
        $schoolClass = $this->editing();

        return $this->resolvedYear = $schoolClass !== null
            ? ($schoolClass->academicYear ?? abort(404))
            : $this->yearOrFail($this);
    }

    /** @return array<string, mixed> 保存する値（school_classes の列） */
    public function toAttributes(): array
    {
        return $this->safe(['name', 'grade', 'classroom_id']);
    }

    /** @return list<int> 担任（チェックを外した教師は外れる） */
    public function teacherIds(): array
    {
        return $this->validatedIds('teacher_ids');
    }

    /** @return list<int> 受講する授業（チェックを外した授業は外れる） */
    public function subjectIds(): array
    {
        return $this->validatedIds('subject_ids');
    }

    /**
     * 受講する授業ごとの教室（授業ID => 曜日 => 教室ID。空は「指定なし」）
     *   教室の列がある画面（subject_rooms_listed）からの保存のときだけ。それ以外は null（教室は変えない）
     *
     * @return array<mixed>|null
     */
    public function subjectRooms(): ?array
    {
        return $this->boolean('subject_rooms_listed') ? Arr::wrap($this->safe()->input('subject_rooms')) : null;
    }

    private function editing(): ?SchoolClass
    {
        $schoolClass = $this->route('schoolClass');

        return $schoolClass instanceof SchoolClass ? $schoolClass : null;
    }
}
