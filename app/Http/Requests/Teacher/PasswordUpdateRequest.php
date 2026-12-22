<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use Illuminate\Foundation\Http\FormRequest;

// 教師が自分のパスワードを変える（Teacher\SettingController::updatePassword）
class PasswordUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // ログイン中の教師かは、ルートの auth:teacher で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            // current_password:teacher … ログイン中の教師の、今のパスワードと一致するか
            'current_password' => ['bail', 'required', 'string', 'current_password:teacher'], // bail … 文字でなければ、照合の前に止める
            // confirmed … password_confirmation（確認用）と同じか
            // different … 今のパスワードと同じものは使えない
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed', 'different:current_password'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'current_password.current_password' => '現在のパスワードが正しくありません。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'password' => '新しいパスワード',
        ];
    }

    // 新しいパスワード（チェックを通った値）
    public function newPassword(): string
    {
        return $this->string('password')->toString();
    }
}
