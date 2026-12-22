<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

// 教師のログイン（Teacher\LoginController::login）
//   ログインIDは、教師の登録と同じ形（半角英数字・ハイフン・アンダースコア）だけ
class TeacherLoginRequest extends LoginRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'login_id' => [
                'required',
                'string',
                'max:50',
                'regex:/^[a-zA-Z0-9_-]+$/',
            ],
            'password' => ['required', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'login_id.regex' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください。',
        ];
    }
}
