<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Models\FaceSample;
use App\Models\Student;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Builder;

final class FaceIndex
{
    private const BUILD_LOCK_SECONDS = 60; // 作り直しにかかる時間の上限（これを過ぎるとロックが外れる）
    private const BUILD_WAIT_SECONDS = 15; // 最初の1回だけ、でき上がりを待つ時間
    private const CANDIDATES = 3;          // identify() が返す候補の数（照合テストの画面に出す）

    public function __construct(
        private readonly CacheRepository $cache, // 索引の置き場所（キーに版番号が入るので、サーバーごとでもよい）
        private readonly Encrypter $encrypter,   // 平均ベクトルは、暗号化してからキャッシュに置く（DB の特徴量と同じく、平文でディスクに置かない）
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
        foreach ($this->centroids() as $studentId => $packed) {
            $vector = unpack('g*', $packed);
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

        // 近かった順の候補（照合テストの画面に出す。受付では使わない）
        $candidates = [];
        foreach (array_slice($scores, 0, self::CANDIDATES, true) as $studentId => $score) {
            $candidates[] = ['student_id' => $studentId, 'similarity' => $score];
        }

        return new MatchResult($accepted, $best, $second, $similarity, $margin, $candidates);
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
                $score = self::dot($unitQuery, $sample->embedding ?? []);
                $scores[$sample->student_id] = max($scores[$sample->student_id] ?? -1.0, $score);
            });

        return $scores;
    }

    /**
     * 生徒ID => 平均ベクトル（float32 を連結したバイナリ文字列）
     * キャッシュには、暗号化した1つの文字列として置く（storage/framework/cache に平文の特徴量を残さない）
     * 版が上がった直後は、作り直すのを1つのリクエストに任せ、ほかのリクエストは直前の版を使う。
     * 直前の版に停止した生徒が残っていても、最終判定の bestScores() が DB で is_active を見直すので通らない。
     *
     * @return array<int, string>
     */
    private function centroids(): array
    {
        $key = "face_centroids_enc:{$this->modelVersion}:v{$this->version->current()}";
        $latestKey = "face_centroids_enc:{$this->modelVersion}:latest";

        $cached = $this->decrypt($this->cache->get($key));
        if ($cached !== null) {
            return $cached;
        }

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->rebuild($key, $latestKey);
        }

        $lock = $store->lock("{$key}:build", self::BUILD_LOCK_SECONDS);
        if ($lock->get()) {
            try {
                return $this->rebuild($key, $latestKey);
            } finally {
                $lock->release();
            }
        }

        // ほかのリクエストが作り直している：直前の版があれば、待たずにそれを使う
        $stale = $this->decrypt($this->cache->get($latestKey));
        if ($stale !== null) {
            return $stale;
        }

        // 直前の版もない（最初の1回）ときだけ、でき上がるのを待つ
        return $lock->block(self::BUILD_WAIT_SECONDS, function () use ($key, $latestKey): array {
            return $this->decrypt($this->cache->get($key)) ?? $this->rebuild($key, $latestKey);
        });
    }

    /** @return array<int, string> */
    private function rebuild(string $key, string $latestKey): array
    {
        $built = $this->buildCentroids();
        $payload = $this->encrypter->encrypt($built);
        $this->cache->put($key, $payload, now()->addDay());
        $this->cache->put($latestKey, $payload, now()->addWeek()); // 次に版が上がったときの「直前の版」

        return $built;
    }

    /**
     * キャッシュから読んだ値を復号する。ない・形が違う・復号できない（APP_KEY を変えた）ときは null（作り直す）
     *
     * @return array<int, string>|null
     */
    private function decrypt(mixed $payload): ?array
    {
        if (! is_string($payload)) {
            return null;
        }
        try {
            $centroids = $this->encrypter->decrypt($payload);
        } catch (DecryptException) {
            return null;
        }

        return is_array($centroids) ? $centroids : null;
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
                $embedding = $sample->embedding ?? []; // 読むたびに復号するので、1回だけ取り出す
                $sum = $sums[$sample->student_id] ?? array_fill(0, count($embedding), 0.0);
                foreach ($embedding as $i => $x) {
                    $sum[$i] += $x;
                }
                $sums[$sample->student_id] = $sum;
            });

        return array_map(static function (array $sum): string {
            $norm = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $sum)));

            return pack('g*', ...array_map(static fn (float $x): float => $norm > 0.0 ? $x / $norm : 0.0, $sum));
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