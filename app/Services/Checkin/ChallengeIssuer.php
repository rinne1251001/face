<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\CheckinChallenge;
use Carbon\CarbonImmutable;

/**
 * 受付ごとにサーバーが発行する使い捨ての値（nonce）と、顔認証のときに求める動作（config/school.php の checkin.challenge）
 *   ・端末は回線が切れても受付を続けられるよう、batch 個まとめてもらっておき、顔認証1回につき1つ使う
 *   ・発行したカメラ（または先生）だけが使える。顔を撮った時刻が、発行から ttl_seconds 秒のうちでなければ断る
 *   ・使ったら request_id を入れる。同じ request_id の再送は通し、別の受付での使い回しは断る
 *   ・求める動作（首を左右に向ける・うなずく）ができたかは、端末（face-checkin.js）が確かめる。
 *     サーバーは「発行した動作と、端末が終えたと言う動作が同じか」だけを確かめる
 */
final readonly class ChallengeIssuer
{
    /** @param  list<string>  $actions */
    public function __construct(
        private bool $enabled,
        private int $ttlSeconds,
        private int $batch,
        private array $actions,
        private int $captureGraceSeconds, // 発行より何秒前に撮った顔まで受け付けるか（入校証をかざしたあとで、値をもらい足したとき）
    ) {}

    public function enabled(): bool
    {
        return $this->enabled && $this->actions !== [];
    }

    /**
     * まとめて発行する
     *
     * @param  array{camera_id: int}|array{teacher_id: int}  $owner
     * @return list<array{nonce: string, action: string, expires_at: string}>
     */
    public function issue(array $owner, CarbonImmutable $now): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $expiresAt = $now->addSeconds($this->ttlSeconds);
        $rows = [];
        for ($i = 0; $i < $this->batch; $i++) {
            $rows[] = [
                'nonce' => bin2hex(random_bytes(32)),
                'action' => $this->actions[random_int(0, count($this->actions) - 1)],
                'camera_id' => $owner['camera_id'] ?? null,
                'teacher_id' => $owner['teacher_id'] ?? null,
                'issued_at' => $now,
                'expires_at' => $expiresAt,
            ];
        }
        CheckinChallenge::query()->insert($rows);

        return array_map(static fn (array $row): array => [
            'nonce' => $row['nonce'],
            'action' => $row['action'],
            'expires_at' => $expiresAt->toIso8601ZuluString('millisecond'),
        ], $rows);
    }

    /**
     * 使う（確かめて、この受付の request_id を入れる）。問題なければ null、だめならその理由
     *
     * @param  array{camera_id: int}|array{teacher_id: int}  $owner
     */
    public function consume(?string $nonce, ?string $action, string $requestId, array $owner, OccurredAt $occurred): ?ChallengeFailure
    {
        if (! $this->enabled()) {
            return null;
        }
        if ($nonce === null || $action === null) {
            return ChallengeFailure::Missing;
        }

        $challenge = CheckinChallenge::query()
            ->where('nonce', $nonce)
            ->when(isset($owner['camera_id']), fn ($q) => $q->where('camera_id', $owner['camera_id'] ?? 0))
            ->when(isset($owner['teacher_id']), fn ($q) => $q->where('teacher_id', $owner['teacher_id'] ?? 0))
            ->first();
        if ($challenge === null) {
            return ChallengeFailure::Unknown;
        }
        if (! hash_equals($challenge->action, $action)) {
            return ChallengeFailure::WrongAction;
        }

        // 顔を撮った時刻（端末の時刻。送られてこなければ届いた時刻）が、発行から期限までの間か
        //   入校証＋顔認証の captured_at は入校証をかざした時刻なので、かざしたあとで値をもらい足したときのために、
        //   発行より captureGraceSeconds 秒前までは受け付ける
        $capturedAt = $occurred->clientCapturedAt ?? $occurred->receivedAt;
        if ($capturedAt->lt($challenge->issued_at->subSeconds($this->captureGraceSeconds)) || $capturedAt->gt($challenge->expires_at)) {
            return ChallengeFailure::Expired;
        }

        // まだ使われていなければ、この受付で使う（同時に2つの受付が使おうとしても、入れられるのは片方だけ）
        $claimed = CheckinChallenge::query()
            ->whereKey($challenge->id)
            ->whereNull('request_id')
            ->update(['request_id' => $requestId, 'used_at' => $occurred->receivedAt]);
        if ($claimed === 1) {
            return null;
        }

        // 使われていた：同じ受付の再送なら通す
        $usedBy = CheckinChallenge::query()->whereKey($challenge->id)->value('request_id');

        return $usedBy === $requestId ? null : ChallengeFailure::Used;
    }
}