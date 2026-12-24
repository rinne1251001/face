<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\StudentLeaveType;
use App\Http\Controllers\Concerns\RedirectsToLeaveForm;
use App\Models\Student;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

// 休学・退学の登録（Admin\StudentLeaveController::store）。ルートの {student}
//   入力エラーは、ふつうの入力エラー（前の画面へ withInput）ではなく、生徒の編集画面の「休学・退学」の欄に戻す
//   （エラーの袋 leave・入力した値 leave_input。RedirectsToLeaveForm）
//   その日を含む年度・期間の重なりなど、データベースを見て確かめることは、コントローラーで続けて確かめる
class StudentLeaveRequest extends FormRequest
{
    use RedirectsToLeaveForm;

    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(StudentLeaveType::class)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            // 休学の最終日（空なら未定）。退学のときは使わない
            'end_date' => ['exclude_unless:type,'.StudentLeaveType::Leave->value, 'nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'note' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'end_date.after_or_equal' => '休学の最終日は、初日と同じか、それより後の日にしてください。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'type' => '種類',
            'start_date' => '初日（退学日）',
            'end_date' => '休学の最終日',
            'note' => 'メモ',
        ];
    }

    // 種類（チェックを通った値）
    public function type(): StudentLeaveType
    {
        return StudentLeaveType::from($this->string('type')->toString());
    }

    // 入力エラーは、生徒の編集画面の「休学・退学」の欄に戻す（入力した値も戻す）
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException($this->backToLeaveForm($this, $this->student(), $validator->errors()->toArray()));
    }

    private function student(): Student
    {
        $student = $this->route('student');
        abort_unless($student instanceof Student, 404);

        return $student;
    }
}
