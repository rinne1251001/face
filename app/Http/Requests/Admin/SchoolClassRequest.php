<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Requests\Concerns\ReadsIds;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\SchoolClass;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// クラスの登録・編集（Admin\SchoolClassController の store・update）。編集のときは、ルートの {schoolClass}
//   年度 … 登録は ?year= の年度（なければ今年度。見つからなければ 404）、編集はそのクラスの年度
//   読み取り専用の年度なら、入力のチェックの前に 403（以前のコントローラーと同じ順）
class SchoolClassRequest extends FormRequest
{
    use ReadsIds; // validatedIds()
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
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.unique' => "{$this->year()->label}には、「:input」というクラスが既にあります。",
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

    private function editing(): ?SchoolClass
    {
        $schoolClass = $this->route('schoolClass');

        return $schoolClass instanceof SchoolClass ? $schoolClass : null;
    }
}