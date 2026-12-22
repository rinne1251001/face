<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * いまの時刻（PSR-20 の時計）。AppServiceProvider が Psr\Clock\ClockInterface に結びつける
 *   CarbonImmutable::now() を返すので、テストの Carbon::setTestNow()・$this->travelTo() がそのまま効く
 *   時刻を固定したいテストでは、ClockInterface に別の時計を結びつけてもよい
 */
final class SystemClock implements ClockInterface
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }
}
