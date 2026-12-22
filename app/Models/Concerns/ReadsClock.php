<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Psr\Clock\ClockInterface;

/**
 * モデルで「いまの時刻」を使うとき（保持期間を過ぎた行を探す prunable() など）
 *   受付の CheckinTime・保持期間の RecordPruning と同じ時計（PSR-20 の ClockInterface）から取る
 *   テストで ClockInterface に固定した時計を結びつければ、モデルの判定もその時刻になる
 *   モデルは Eloquent が new で作る（コンテナが作らない）ので、コンストラクタでは受け取れない。ここでだけコンテナから取る
 */
trait ReadsClock
{
    protected static function clockNow(): CarbonImmutable
    {
        return CarbonImmutable::instance(Container::getInstance()->make(ClockInterface::class)->now());
    }
}
