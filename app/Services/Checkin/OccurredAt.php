<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use Carbon\CarbonImmutable;

// 出席・遅刻の判定に使う「打刻が起きた時刻」（CheckinTime::resolve() が作る）
final readonly class OccurredAt
{
    public function __construct(
        public CarbonImmutable $at,
        public bool $fromClient, // 端末の captured_at を採用したか（false ならサーバーに届いた時刻）
    ) {}
}