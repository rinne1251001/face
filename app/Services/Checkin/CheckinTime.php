<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use Carbon\CarbonImmutable;

// 打刻が起きた時刻を決める
//   端末の captured_at は、サーバーに届いた時刻との差が許容範囲のときだけ使う
//   範囲の外（端末の時計の狂い・書き換え）や、送られてこなかったときは、届いた時刻で判定する
//   許容範囲は config/school.php の checkin.max_client_lag_seconds / max_client_lead_seconds
final readonly class CheckinTime
{
    public const CLIENT_FORMAT = 'Y-m-d\TH:i:s.v\Z';    // 端末が送る captured_at の形（JS の Date#toISOString()。例：2026-12-07T00:00:00.123Z）
    private int $maxLagSeconds;  // 端末で起きてから届くまでの許容遅延（再送を含む）
    private int $maxLeadSeconds; // 端末の時計が進んでいる許容幅

    // 引数を省くと config の値を使う（テストでは値を直接渡せる）
    public function __construct(?int $maxLagSeconds = null, ?int $maxLeadSeconds = null)
    {
        $this->maxLagSeconds = $maxLagSeconds ?? config()->integer('school.checkin.max_client_lag_seconds', 120);
        $this->maxLeadSeconds = $maxLeadSeconds ?? config()->integer('school.checkin.max_client_lead_seconds', 5);
    }

    public function resolve(?string $capturedAt, CarbonImmutable $receivedAt): OccurredAt
    {
        if ($capturedAt === null) {
            return new OccurredAt($receivedAt, false);
        }

        $client = CarbonImmutable::parse($capturedAt)->setTimezone($receivedAt->getTimezone());
        $lag = $receivedAt->getTimestamp() - $client->getTimestamp(); // 正の値：端末の時刻のほうが前

        if ($lag > $this->maxLagSeconds || $lag < -$this->maxLeadSeconds) {
            return new OccurredAt($receivedAt, false);
        }

        // 端末の時計が少し進んでいても、届いた時刻より後にはしない
        return new OccurredAt($client->lessThan($receivedAt) ? $client : $receivedAt, true);
    }
}