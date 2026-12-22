<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Faces;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 照合テスト（Admin\FaceMatchController::match）。ブラウザで作った顔の特徴量を送ってくる
//   特徴量の中身（数字の配列か・次元数）は、コントローラーで FaceVector::normalize() が確かめる
class FaceMatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],
            // なりすまし対策の値（カメラで照合したときだけ送られてくる。画像ファイルのときは null）
            'real' => ['nullable', 'numeric', 'between:0,1'],
            'live' => ['nullable', 'numeric', 'between:0,1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'model_version.in' => 'モデルのバージョンがサーバー設定と一致しません。',
        ];
    }
}
