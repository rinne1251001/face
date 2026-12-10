<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Models\CheckinEmbedding;

/**
 * 送られた特徴量の使い回し（リプレイ）の検知（config/face.php の replay）
 *   本物のカメラで撮り直せば、同じ人でも特徴量は少しずつ違う（同じ人どうしでも、ふつうは 0.85〜0.97 くらい）。
 *   照合の相手の生徒について、過去の送信（別の request_id）とほとんど同じ（similarity 以上）なら、
 *   保存しておいた特徴量を送り直したものとみなす。
 *   ・比べるのは、その生徒の新しい順に max_compare 件、window_days 日前まで
 *   ・同じ request_id の再送は比べない（送り直しは使い回しではない）
 *   ・数値を少しずつ変えて送られると見分けられない。サーバーの使い捨ての値（ChallengeIssuer）と組み合わせて使う
 */
final readonly class ReplayGuard
{
    public function __construct(
        private bool $enabled,
        private float $similarity,
        private int $windowDays,
        private int $maxCompare,
        private string $modelVersion,
    ) {}

    /**
     * 過去の送信とほとんど同じか
     *
     * @param  list<float>  $unitQuery  正規化済みの特徴量
     */
    public function isReplay(int $studentId, array $unitQuery, string $requestId): bool
    {
        if (! $this->enabled) {
            return false;
        }

        $found = false;
        CheckinEmbedding::query()
            ->select(['id', 'embedding'])
            ->where('student_id', $studentId)
            ->where('model_version', $this->modelVersion)
            ->where('request_id', '!=', $requestId)
            ->where('created_at', '>=', now()->subDays($this->windowDays))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($this->maxCompare)
            ->get()
            ->each(function (CheckinEmbedding $past) use ($unitQuery, &$found): bool {
                $found = self::dot($unitQuery, $past->embedding ?? []) >= $this->similarity;

                return ! $found; // 見つかったら、そこでやめる
            });

        return $found;
    }

    /**
     * 今回の送信を残す（次からの比べる相手にする）
     *
     * @param  list<float>  $unitQuery
     */
    public function remember(int $studentId, array $unitQuery, string $requestId, ?int $matchLogId): void
    {
        if (! $this->enabled) {
            return;
        }

        CheckinEmbedding::query()->create([
            'student_id' => $studentId,
            'match_log_id' => $matchLogId,
            'request_id' => $requestId,
            'embedding' => $unitQuery,
            'model_version' => $this->modelVersion,
        ]);
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private static function dot(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            return -1.0;
        }
        $sum = 0.0;
        foreach ($a as $i => $x) {
            $sum += $x * $b[$i];
        }

        return $sum;
    }
}