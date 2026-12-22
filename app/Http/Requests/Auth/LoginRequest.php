<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

// ログイン（管理者・カメラ。Admin\LoginController・Camera\LoginController の login。教師は TeacherLoginRequest で、同じチェックを使う）
//   ログインの試行回数の制限（LoginAttempts）と、ID・パスワードの照合は、コントローラーでする
//   ログインIDの形（半角英数字・ハイフン・アンダースコアだけ）を、試行回数を数える前に確かめる
//     データベースの照合順序（utf8mb4_unicode_ci）では、見えない文字をはさんだ ID や、記号の付いた文字（à など）・全角の文字の ID も、
//     もとの ID と同じとみなされる。回数は文字列ごとに数えるので、書き方を替えるだけで、回数の制限をすり抜けられてしまうため
class LoginRequest extends FormRequest
{
    // ログインIDに使える文字（教室のカメラの画面のパスワード確認 CameraUnlock でも使う）
    public const LOGIN_ID_PATTERN = '/^[a-zA-Z0-9_-]+$/D';

    public const LOGIN_ID_MESSAGE = 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください。';

    public function authorize(): bool
    {
        return true; // ログインの前なので、誰でも送れる
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'login_id' => ['required', 'string', 'max:50', 'regex:'.self::LOGIN_ID_PATTERN],
            'password' => ['required', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['login_id.regex' => self::LOGIN_ID_MESSAGE];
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
