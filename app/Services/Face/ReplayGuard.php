<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Models\CheckinEmbedding;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * 送られた特徴量の使い回し（リプレイ）の検知（config/face.php の replay）
 *   本物のカメラで撮り直せば、同じ人でも特徴量は少しずつ違う（同じ人どうしでも、ふつうは 0.85〜0.97 くらい）。
 *   照合の相手の生徒について、過去の送信（別の request_id）と同じ・ほとんど同じ（similarity 以上）なら、
 *   保存しておいた特徴量を送り直したものとみなす。
 *   1. まったく同じ値 … 特徴量の HMAC（fingerprint）で、索引から見つける（復号しない。件数にかかわらず window_days 日前まで）
 *   2. ほとんど同じ値 … その生徒の新しい順に max_compare 件だけ復号して比べる
 *      比べない古い分は、特徴量を消して、HMAC だけを残す（forgetOldEmbeddings()。使わない生体データを持ち続けないように）
 *   ・同じ request_id の再送は比べない（送り直しは使い回しではない）
 *   ・数値を少しずつ変えて送られると見分けられない。サーバーの使い捨ての値（ChallengeIssuer）と組み合わせて使う
 */
final readonly class ReplayGuard
{
    private const FORGET_CHUNK = 100; // 1回の受付で、古い特徴量を何件まで消すか

    public function __construct(
        private bool $enabled,
        private float $similarity,
        private int $windowDays,
        private int $maxCompare,
        private string $modelVersion,
        #[\SensitiveParameter] private string $fingerprintKey, // HMAC の鍵（AppServiceProvider が生体データ用の鍵から作る。FaceDataEncrypter::hmac()）
        private ClockInterface $clock, // いまの時刻（比べる過去の送信の範囲 window_days を決める。受付の CheckinTime と同じ時計）
    ) {}

    /**
     * 過去の送信と同じ・ほとんど同じか
     *
     * @param  list<float>  $unitQuery  正規化済みの特徴量
     */
    public function isReplay(int $studentId, array $unitQuery, string $requestId): bool
    {
        if (! $this->enabled) {
            return false;
        }
        $since = CarbonImmutable::instance($this->clock->now())->subDays($this->windowDays);

        // 1. まったく同じ値の送り直し（索引 student_id, fingerprint だけで見つかる）
        $exact = CheckinEmbedding::query()
            ->where('student_id', $studentId)
            ->where('fingerprint', $this->fingerprint($unitQuery))
            ->where('request_id', '!=', $requestId)
            ->where('created_at', '>=', $since)
            ->exists();
        if ($exact) {
            return true;
        }

        // 2. ほとんど同じ値（新しい順に maxCompare 件だけ復号して比べる）
        if ($this->maxCompare < 1) {
            return false;
        }

        return CheckinEmbedding::query()
            ->select(['id', 'embedding'])
            ->where('student_id', $studentId)
            ->where('model_version', $this->modelVersion)
            ->whereNotNull('embedding') // 古い分は消してある（forgetOldEmbeddings()）
            ->where('request_id', '!=', $requestId)
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($this->maxCompare)
            ->get()
            ->contains(fn (CheckinEmbedding $past): bool => FaceVector::dot($unitQuery, $past->embedding ?? []) >= $this->similarity);
    }

    /**
     * 今回の送信を残す（次からの比べる相手にする）
     *   同じ生徒の同じ特徴量が、もう残っていれば一意制約違反（別の request_id の受付が、同時に先に書いた。呼ぶ側の MatchFace が使い回しとして断る）
     *
     * @param  list<float>  $unitQuery
     *
     * @throws UniqueConstraintViolationException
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
            'fingerprint' => $this->fingerprint($unitQuery),
            'model_version' => $this->modelVersion,
        ]);
        $this->forgetOldEmbeddings($studentId);
    }

    /**
     * 比べない古い送信（新しい順に maxCompare 件より後ろ）の特徴量を消す
     *   行と HMAC（fingerprint）は残すので、まったく同じ値の送り直しは、これまでどおり window_days 日前まで見つかる
     *   先に ID を読んでから、主キーで消す：生徒の行の範囲をロックすると、同じ生徒の受付が同時に届いたときに、
     *   お互いの INSERT を待ち合ってデッドロックになるため
     *   ふだんは1回の受付で1件。前から残っている分は、FORGET_CHUNK 件ずつ、受付のたびに減っていく
     */
    private function forgetOldEmbeddings(int $studentId): void
    {
        $old = CheckinEmbedding::query()
            ->where('student_id', $studentId)
            ->whereNotNull('embedding')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->offset(max(0, $this->maxCompare))
            ->limit(self::FORGET_CHUNK)
            ->pluck('id')
            ->sort()
            ->values();

        if ($old->isNotEmpty()) {
            CheckinEmbedding::query()->whereKey($old->all())->update(['embedding' => null]);
        }
    }

    /**
     * 正規化した特徴量の HMAC（float32 にそろえてから求める。保存する特徴量と同じ精度）
     *   同じ値が送られれば、いつも同じ値になる。特徴量そのものは索引に置かない
     *   照合ログにも残し、同じ request_id の再送が最初の送信と同じ特徴量かを確かめるのに使う（MatchFace）
     *   使い回しの検知を使わない設定（enabled が false）でも求められる
     *
     * @param  list<float>  $unitQuery
     */
    public function fingerprint(array $unitQuery): string
    {
        return hash_hmac('sha256', $this->modelVersion.'|'.pack('g*', ...$unitQuery), $this->fingerprintKey);
    }
}
