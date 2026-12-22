<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\AcademicYear;
use App\Models\Department;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Psr\Clock\ClockInterface;

// 学科の登録・編集（Admin\DepartmentController の store・update）。編集のときは、ルートの {department}
class DepartmentRequest extends FormRequest
{
    private ?int $minYears = null;

    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $department = $this->editing();
        $minYears = $this->minYears();

        return [
            'name' => ['required', 'string', 'max:50', Rule::unique('departments')->ignore($department)],
            'years' => ['required', 'integer', 'between:1,6', "min:{$minYears}"],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $minYears = $this->minYears();

        return [
            'years.min' => "在校生に{$minYears}年生がいるため、修業年限は{$minYears}年より短くできません。",
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => '学科名',
            'years' => '修業年限',
        ];
    }

    /** @return array<string, mixed> 保存する値（departments の列） */
    public function toAttributes(): array
    {
        return $this->safe(['name', 'years']);
    }

    // 修業年限は、この学科の在校生（今年度とこれからの年度の在籍）のいちばん上の学年より短くできない
    // （短くすると、その学年の生徒が年度更新のときに進級も卒業もできなくなるため）
    //   rules() と messages() で同じ値を使うので、1回だけ求める
    private function minYears(): int
    {
        if ($this->minYears !== null) {
            return $this->minYears;
        }

        $department = $this->editing();
        if ($department === null) {
            return $this->minYears = 1;
        }

        $maxGrade = $department->enrollments()
            ->whereIn('academic_year_id', AcademicYear::query()->whereDate('end_date', '>=', $this->container->make(ClockInterface::class)->now())->select('id'))
            ->max('grade'); // 在籍がなければ null

        return $this->minYears = max(1, is_numeric($maxGrade) ? (int) $maxGrade : 0);
    }

    private function editing(): ?Department
    {
        $department = $this->route('department');

        return $department instanceof Department ? $department : null;
    }
}
