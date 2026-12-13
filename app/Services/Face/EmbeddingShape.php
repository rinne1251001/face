<?php

declare(strict_types=1);

namespace App\Services\Face;

/**
 * 受け付ける特徴量の次元数（config/face.php の min_dimension・max_dimension）
 *   FaceVector::normalize() が使う設定の値。AppServiceProvider がコンテナに結びつける
 *   テストでは、この値を直接作って normalize() に渡せる
 */
final readonly class EmbeddingShape
{
    public function __construct(
        public int $minDimension,
        public int $maxDimension,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            config()->integer('face.min_dimension', 64),
            config()->integer('face.max_dimension', 2048),
        );
    }

    public function allows(int $dimension): bool
    {
        return $dimension >= $this->minDimension && $dimension <= $this->maxDimension;
    }
}