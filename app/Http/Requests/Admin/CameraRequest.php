<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Camera;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 教室のカメラの登録・編集（Admin\CameraController の store・update）
//   編集のときは、ルートの {camera}。教室・ログインIDの重なりは、このカメラ自身を除いて確かめる
//   パスワードは、編集で空欄なら変えない
class CameraRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $camera = $this->editing();

        return [
            // 1つの教室に1台（編集のときは、このカメラ自身を除いて確かめる）
            'classroom_id' => ['required', 'exists:classrooms,id', Rule::unique('cameras', 'classroom_id')->ignore($camera)],
            // ログインID：必須（編集画面にも今のIDが入っている）。半角の英数字・ハイフン・アンダーバーだけ。ほかのカメラと重ならない
            'login_id' => ['required', 'string', 'min:5', 'max:50', 'alpha_dash:ascii', Rule::unique('cameras', 'login_id')->ignore($camera)],
            // 確認欄（password_confirmation）と同じでなければ断る（打ち間違えたまま保存しないように）
            'password' => [$camera !== null ? 'nullable' : 'required', 'required_with:password_confirmation', 'string', 'min:8', 'max:100', 'confirmed'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'password.required_with' => 'パスワードを変えるときは、パスワードと確認の2つとも入力してください。',
            'password.confirmed' => 'パスワードと、確認のためのパスワードが一致しません。',
            'classroom_id.unique' => 'この教室には、もうカメラがあります。',
            'login_id.unique' => 'このログインIDは、ほかのカメラで使われています。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'classroom_id' => '教室名',
            'login_id' => 'ログインID',
            'password' => 'パスワード',
        ];
    }

    /**
     * 保存する値（cameras の列）。パスワードが空欄なら入れない（今のまま）
     *   can_login … チェックを外すと送られてこないので false（ログイン中のカメラも、次の操作でログアウトになる）
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        $data = $this->safe(['classroom_id', 'login_id', 'password']);
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        return $data + ['can_login' => $this->boolean('can_login')];
    }

    // 編集しているカメラ（登録のときは null）
    private function editing(): ?Camera
    {
        $camera = $this->route('camera');

        return $camera instanceof Camera ? $camera : null;
    }
}
