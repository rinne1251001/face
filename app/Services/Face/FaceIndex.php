<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Models\FaceSample;
use App\Models\Student;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Builder;

final class FaceIndex
{
    public function __construct(
        private readonly CacheRepository $cache, // 全サーバー共有のストア
        private readonly FaceIndexVersion $version,
        private readonly string $modelVersion,
        private readonly float $threshold,
        private readonly float $margin,
    ) {}

    /**
     * 入校証の持ち主と照合する（全校の索引は読まない）。
     * 比べる相手は「この教室で受付中の授業の受講者」に限り、他人のほうが近ければ不一致にする。
     *
     * @param list<float> $unitQuery 正規化済みの特徴量
     * @param list<int> $rivalIds
     */
    public function verify(Student $owner, array $unitQuery, array $rivalIds): MatchResult
    {
        $scores = $this->bestScores([$owner->id, ...$rivalIds], $unitQuery);
        $ownerScore = $scores[$owner->id] ?? null;
        unset($scores[$owner->id]);
        arsort($scores);
        $rivalId = array_key_first($scores);
        $margin = $ownerScore !== null && $rivalId !== null ? $ownerScore - $scores[$rivalId] : null;

        $accepted = $ownerScore !== null
            && $ownerScore >= $this->threshold
            && ($margin === null || $margin >= $this->margin);

        return new MatchResult($accepted, $owner->id, $rivalId, $ownerScore, $margin);
    }

    /**
     * 顔のみの受付：生徒ごとの平均ベクトルで上位 $k 人に絞り、その人たちの写真とだけ照合する。
     * 1,000人×5枚なら、内積は 5,000 回から約 1,025 回に、読み込む量は約 20MB から約 4MB になる。
     *
     * @param list<float> $unitQuery
     */
    public function identify(array $unitQuery, int $k = 5): MatchResult
    {
        $coarse = [];
        foreach ($this->centroids() as $studentId => $encoded) {
            $binary = base64_decode($encoded, true);
            $vector = $binary === false ? false : unpack('g*', $binary);
            if ($vector !== false) {
                $coarse[$studentId] = self::dot($unitQuery, array_values($vector));
            }
        }
        arsort($coarse);

        $scores = $this->bestScores(array_slice(array_keys($coarse), 0, $k), $unitQuery);
        arsort($scores);
        $ids = array_keys($scores);
        $best = $ids[0] ?? null;
        $second = $ids[1] ?? null;
        $similarity = $best === null ? null : $scores[$best];
        $margin = $similarity === null || $second === null ? null : $similarity - $scores[$second];

        $accepted = $similarity !== null
            && $similarity >= $this->threshold
            && ($margin === null || $margin >= $this->margin);

        return new MatchResult($accepted, $best, $second, $similarity, $margin);
    }

    /**
     * @param list<int> $studentIds
     * @param list<float> $unitQuery
     * @return array<int, float> 生徒ID => いちばん近い写真との類似度
     */
    private function bestScores(array $studentIds, array $unitQuery): array
    {
        $scores = [];
        FaceSample::query()
            ->select(['id', 'student_id', 'embedding'])
            ->where('model_version', $this->modelVersion)
            ->whereIn('student_id', array_values(array_unique($studentIds)))
            ->whereHas('student', static fn (Builder $q) => $q->where('is_active', true))
            ->lazyById(200)
            ->each(function (FaceSample $sample) use (&$scores, $unitQuery): void {
                $score = self::dot($unitQuery, $sample->embedding);
                $scores[$sample->student_id] = max($scores[$sample->student_id] ?? -1.0, $score);
            });

        return $scores;
    }

    /** @return array<int, string> 生徒ID => 平均ベクトル（float32 を連結し base64 にした文字列） */
    private function centroids(): array
    {
        // 版は DB にあるので、どのサーバーでも同じキーになる
        $key = "face_centroids:{$this->modelVersion}:v{$this->version->current()}";

        $cached = $this->cache->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->buildCentroids();
        }

        // 版が上がった直後に全リクエストが一斉に作り直さないよう、作るのは1つだけ
        return $store->lock("{$key}:build", 30)->block(10, function () use ($key): array {
            $cached = $this->cache->get($key);
            if (is_array($cached)) {
                return $cached;
            }
            $built = $this->buildCentroids();
            $this->cache->put($key, $built, now()->addDay());

            return $built;
        });
    }

    /** @return array<int, string> */
    private function buildCentroids(): array
    {
        $sums = [];
        FaceSample::query()
            ->select(['id', 'student_id', 'embedding'])
            ->where('model_version', $this->modelVersion)
            ->whereHas('student', static fn (Builder $q) => $q->where('is_active', true))
            ->lazyById(500)
            ->each(function (FaceSample $sample) use (&$sums): void {
                $sum = $sums[$sample->student_id] ?? array_fill(0, count($sample->embedding), 0.0);
                foreach ($sample->embedding as $i => $x) {
                    $sum[$i] += $x;
                }
                $sums[$sample->student_id] = $sum;
            });

            return array_map(static function (array $sum): string {
                $norm = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $sum)));

                return base64_encode(pack('g*', ...array_map(static fn (float $x): float => $norm > 0.0 ? $x / $norm : 0.0, $sum)));
            }, $sums);
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function dot(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            return -1.0; // 次元が違う（モデル違い）なら一致させない
        }
        $sum = 0.0;
        foreach ($a as $i => $x) {
            $sum += $x * $b[$i];
        }

        return $sum;
    }
}