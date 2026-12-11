<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Services\Face\FaceVector;

/**
 * 顔認証の受付の FormRequest（CameraCheckinRequest・TeacherCheckinRequest）で、特徴量の形を確かめて長さ1にそろえる
 *   入力のチェック（rules()）を通ったあと、コントローラーに渡る前にする（passedValidation()）。
 *   形が正しくない送信は、ここで 422 になる（サーバーが発行した使い捨ての値を、使ってしまう前に断る）
 */
trait NormalizesEmbedding
{
    /** @var list<float>|null 長さ1にそろえた特徴量 */
    private ?array $unitEmbedding = null;

    protected function passedValidation(): void
    {
        $this->unitEmbedding = FaceVector::normalize($this->input('embedding'));
    }

    /**
     * 長さ1にそろえた特徴量
     *
     * @return list<float>
     */
    public function unitEmbedding(): array
    {
        return $this->unitEmbedding ??= FaceVector::normalize($this->input('embedding'));
    }
}