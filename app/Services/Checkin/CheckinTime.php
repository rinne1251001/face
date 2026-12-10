<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Enums\TimeSource;
use Carbon\CarbonImmutable;

// 打刻が起きた時刻を決める（config/school.php の checkin）
//   端末の captured_at と、サーバーに届いた時刻の差（lag）で決める
//     -max_client_lead_seconds 〜 max_client_lag_seconds … 端末の時刻（Client）
//     max_client_lag_seconds 〜 max_delayed_seconds で、同じ日 … 端末の時刻（ClientDelayed・先生の確認が必要）
//                                                              回線が切れていて、端末にためておいた送信があとから届いたとき
//     それ以外（端末の時計が先に進みすぎ・古すぎる・日付が違う）  … サーバーに届いた時刻（Server）
//   送られてこなかったときも、届いた時刻（Server）
//   端末の時刻を使わなかったときも、送られてきた値は clientCapturedAt に残す（監査のため）
final readonly class CheckinTime
{
    public const CLIENT_FORMAT = 'Y-m-d\TH:i:s.v\Z';    // 端末が送る captured_at の形（JS の Date#toISOString()。例：2026-12-07T00:00:00.123Z）
    private int $maxLagSeconds;     // 端末で起きてから届くまでの許容遅延（再送を含む）
    private int $maxLeadSeconds;    // 端末の時計が進んでいる許容幅
    private int $maxDelayedSeconds; // 端末にためておいた送信を、何秒前の分まで受け付けるか

    // 引数を省くと config の値を使う（テストでは値を直接渡せる）
    public function __construct(?int $maxLagSeconds = null, ?int $maxLeadSeconds = null, ?int $maxDelayedSeconds = null)
    {
        $this->maxLagSeconds = $maxLagSeconds ?? config()->integer('school.checkin.max_client_lag_seconds', 120);
        $this->maxLeadSeconds = $maxLeadSeconds ?? config()->integer('school.checkin.max_client_lead_seconds', 5);
        $this->maxDelayedSeconds = max(
            $this->maxLagSeconds,
            $maxDelayedSeconds ?? config()->integer('school.checkin.max_delayed_seconds', 6 * 3600),
        );
    }

    public function resolve(?string $capturedAt, CarbonImmutable $receivedAt): OccurredAt
    {
        if ($capturedAt === null) {
            return new OccurredAt($receivedAt, TimeSource::Server, $receivedAt);
        }

        $client = CarbonImmutable::parse($capturedAt)->setTimezone($receivedAt->getTimezone());
        $lag = $receivedAt->getTimestamp() - $client->getTimestamp(); // 正の値：端末の時刻のほうが前

        // 端末の時計が進みすぎている（起きていないはずの時刻）
        if ($lag < -$this->maxLeadSeconds) {
            return new OccurredAt($receivedAt, TimeSource::Server, $receivedAt, $client);
        }

        // ふつうの送信（送り直しを含む）。端末の時計が少し進んでいても、届いた時刻より後にはしない
        if ($lag <= $this->maxLagSeconds) {
            return new OccurredAt($client->lessThan($receivedAt) ? $client : $receivedAt, TimeSource::Client, $receivedAt, $client);
        }

        // 回線が切れていて、あとから届いた送信（同じ日の分だけ）
        if ($lag <= $this->maxDelayedSeconds && $client->isSameDay($receivedAt)) {
            return new OccurredAt($client, TimeSource::ClientDelayed, $receivedAt, $client, needsReview: true);
        }

        return new OccurredAt($receivedAt, TimeSource::Server, $receivedAt, $client);
    }
}