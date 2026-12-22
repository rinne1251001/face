<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

// ログイン（管理者・カメラ。Admin\LoginController・Camera\LoginController の login）
//   教師は、ログインIDの形も確かめる TeacherLoginRequest
//   ログインの試行回数の制限（LoginAttempts）と、ID・パスワードの照合は、コントローラーでする
class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // ログインの前なので、誰でも送れる
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'login_id' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ];
    }

    // 入力されたログインID（試行回数の制限に使う）
    public function loginId(): string
    {
        return $this->string('login_id')->toString();
    }

    /** @return array{login_id: string, password: string} Auth::attempt() に渡す値 */
    public function credentials(): array
    {
        return [
            'login_id' => $this->loginId(),
            'password' => $this->string('password')->toString(),
        ];
    }
}
