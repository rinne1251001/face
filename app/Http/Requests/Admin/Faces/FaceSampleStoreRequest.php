<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Faces;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 顔写真の登録（Admin\FaceSampleController::store）。決まった枚数の写真と特徴量を、まとめて送ってくる
//   特徴量の中身と写真（JPEG か）は、コントローラーで FaceVector::normalize()・FaceImageStore が確かめる
class FaceSampleStoreRequest extends FormRequest
{
    // 1回の登録で撮る枚数（登録するたびに、それまでの写真を全部消して、この枚数に入れ替える）
    //   resources/js/face-register.js の TARGET と同じ数にする
    public const SAMPLES_PER_REGISTRATION = 5;

    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'samples' => ['required', 'array', 'size:'.self::SAMPLES_PER_REGISTRATION],
            'samples.*.embedding' => ['required', 'array'],
            'samples.*.image' => ['required', 'string', 'max:3000000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'model_version.in' => 'モデルのバージョンがサーバー設定と一致しません。',
            'samples.size' => '顔写真は'.self::SAMPLES_PER_REGISTRATION.'枚そろえて登録してください。撮り直してください。',
        ];
    }
}