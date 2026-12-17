<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use Psr\Log\LoggerInterface;

/**
 * 受付の監査ログ（config/logging.php の checkin チャネル。storage/logs/checkin-日付.log）
 *   照合ログ（match_logs）に残らない「断った受付」を残す。偽の値を送り続けられていないかを、あとから調べるため
 *   残すもの：理由・端末（camera_id / teacher_id）・request_id・接続元の IP・使い捨ての値の先頭8文字
 *   残さないもの：顔の特徴量・使い捨ての値の全体（値そのものは秘密ではないが、ログから使い回せないように）
 */
final readonly class CheckinAudit
{
    public function __construct(private LoggerInterface $logger) {}

    /**
     * 使い捨ての値・動作が合わずに断った（MatchFace の 1.）
     *
     * @param  array{teacher_id: int}|array{camera_id: int}  $source
     */
    public function challengeFailed(ChallengeFailure $failure, string $requestId, array $source, ?string $nonce, ?string $ip): void
    {
        $this->logger->warning('checkin.challenge_failed', [
            'reason' => $failure->value,
            'request_id' => $requestId,
            ...$source,
            'ip' => $ip,
            'nonce_prefix' => $nonce === null ? null : substr($nonce, 0, 8),
        ]);
    }
}