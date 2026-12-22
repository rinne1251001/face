<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\FaceSample;
use App\Models\Student;

/**
 * テスト用の顔の特徴量（乱数で作った長さ1のベクトル）
 *   registerFace() で生徒に1枚登録し、capture() でその顔に小さなずれを足した「撮った顔」を作る
 *   （登録した顔との類似度は約 0.89。しきい値より上で、使い回しの判定（0.995）には引っかからない）
 */
trait FakeFaces
{
    private const FACE_DIMENSION = 1024; // faceres と同じ次元数

    /** @var array<int, list<float>> 生徒ID => 登録した顔 */
    private array $faces = [];

    protected function registerFace(Student $student): void
    {
        mt_srand(1000 + $student->id); // 生徒ごとに決まった顔（失敗したときに同じ状況をくり返せるように）
        $this->faces[$student->id] = self::unitVector(self::gaussian(self::FACE_DIMENSION));
        FaceSample::query()->create([
            'student_id' => $student->id,
            'image_path' => null,
            'embedding' => $this->faces[$student->id],
            'dimension' => self::FACE_DIMENSION,
            'model_version' => config('face.model_version'),
        ]);
    }

    /** @return list<float> 登録した顔に、毎回違う小さなずれを足したもの */
    protected function capture(Student $student): array
    {
        $noise = self::unitVector(self::gaussian(self::FACE_DIMENSION));

        return self::unitVector(array_map(fn (float $v, float $n): float => $v + 0.5 * $n, $this->faces[$student->id], $noise));
    }

    /** @return list<float> 正規分布の乱数（Box–Muller） */
    private static function gaussian(int $n): array
    {
        $values = [];
        for ($i = 0; $i < $n; $i++) {
            $u = max(mt_rand() / mt_getrandmax(), 1e-12);
            $v = mt_rand() / mt_getrandmax();
            $values[] = sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
        }

        return $values;
    }

    /**
     * @param  list<float>  $vector
     * @return list<float>
     */
    private static function unitVector(array $vector): array
    {
        $norm = sqrt(array_sum(array_map(fn (float $v): float => $v * $v, $vector))) ?: 1.0;

        return array_map(fn (float $v): float => $v / $norm, $vector);
    }
}
