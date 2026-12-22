<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Enums\TimeSource;
use App\Services\Checkin\OccurredAt;
use Carbon\CarbonImmutable;

/**
 * 顔認証の送信を見分ける値（MatchFace が照合ログに残し、同じ request_id の再送のときに比べる）
 *   fingerprint    … 正規化した特徴量の HMAC（ReplayGuard::fingerprint()。特徴量そのものは残さない）
 *   challengeNonce … この受付で使った使い捨ての値（使わない設定なら null）
 *   occurred       … この送信が届いた時刻と、判定に使う時刻（再送を受け付ける期間と日付の確認に使う。照合ログに、写した時刻として残す）
 */
final readonly class SubmissionBinding
{
    public function __construct(
        public string $fingerprint,
        public ?string $challengeNonce,
        public OccurredAt $occurred,
    ) {}

    /** @return array{fingerprint: string, challenge_nonce: string|null, captured_at: CarbonImmutable, time_source: TimeSource} 照合ログに入れる値 */
    public function toLogAttributes(): array
    {
        return [
            'fingerprint' => $this->fingerprint,
            'challenge_nonce' => $this->challengeNonce,
            'captured_at' => $this->occurred->at,
            'time_source' => $this->occurred->source,
        ];
    }
}
