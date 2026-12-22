<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 使い捨ての値をもらうとき（教室のカメラ・先生の受付の challenges）に送られてくる値のチェック
 *   batch_id … この補充1回分のキー（端末が作る UUID）。返事が届くまで、送り直しでも同じ値
 *              同じ batch_id なら前と同じ値を返すので、返事が回線で失われても、だれも持っていない値が増えない
 *              サーバーで作ると送り直しのたびに別の補充になるので、必須にする（request_id と同じ考え方。ReadsCheckinMeta）
 */
class ChallengeBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // ログイン中のカメラ・担当の先生かは、ルートの auth と can で確かめ済み
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['batch_id' => ['required', 'uuid']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'batch_id.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'batch_id.uuid' => '補充のキーが正しくありません。ページを再読み込みしてください。',
        ];
    }

    public function batchId(): string
    {
        return strtolower($this->string('batch_id')->toString());
    }
}
