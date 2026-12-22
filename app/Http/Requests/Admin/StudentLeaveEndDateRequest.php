<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Concerns\RedirectsToLeaveForm;
use App\Models\StudentLeave;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

// 休学の最終日の変更（Admin\StudentLeaveController::update）。ルートの {studentLeave}
//   退学には最終日がないので、入力のチェックの前に 404（以前のコントローラーと同じ順）
//   入力エラーは、生徒の編集画面の「休学・退学」の欄に戻す（入力した値は「登録」の欄に戻さない）
//   年度・期間の重なりなど、データベースを見て確かめることは、コントローラーで続けて確かめる
class StudentLeaveEndDateRequest extends FormRequest
{
    use RedirectsToLeaveForm;

    public function authorize(): bool
    {
        abort_if($this->leave()->isWithdrawal(), 404); // 退学には最終日がない（取り消して登録し直す）

        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$this->leave()->start_date->toDateString()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'end_date.after_or_equal' => '休学の最終日は、初日（'.$this->leave()->start_date->format('Y/m/d').'）と同じか、それより後の日にしてください。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'end_date' => '休学の最終日',
        ];
    }

    // 入力エラーは、生徒の編集画面の「休学・退学」の欄に戻す（入力した値は戻さない）
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException($this->backToLeaveForm($this, $this->leave()->student()->firstOrFail(), $validator->errors()->toArray(), keepInput: false));
    }

    private function leave(): StudentLeave
    {
        $leave = $this->route('studentLeave');
        abort_unless($leave instanceof StudentLeave, 404);

        return $leave;
    }
}
