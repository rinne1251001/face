<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Services\Face\EmbeddingShape;
use App\Services\Face\FaceVector;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * 特徴量の形の確認と正規化（FaceVector::normalize()）
 *   受け付ける次元数（EmbeddingShape）は、呼ぶ側が渡す（コンテナを読まない）
 */
class FaceVectorTest extends TestCase
{
    public function test_normalize_uses_the_given_shape(): void
    {
        $shape = new EmbeddingShape(2, 3);

        $this->assertSame([0.6, 0.8], FaceVector::normalize([3, 4], $shape));

        try {
            FaceVector::normalize([1, 2, 3, 4], $shape, 'samples.0.embedding');
            $this->fail('次元数が範囲の外なら断る');
        } catch (ValidationException $e) {
            $this->assertSame(['samples.0.embedding' => ['特徴量の形式が正しくありません。']], $e->errors());
        }
    }
}
