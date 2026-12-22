<?php

declare(strict_types=1);

namespace App\Services;

use LogicException;

/**
 * 時限の時刻と、受付を始める時刻（config/school.php の periods・checkin.opens_before）
 *   受付時間（CheckinWindow）を作るときに使う設定の値。AppServiceProvider がコンテナに結びつける
 *   テストでは、この値を直接作って CheckinWindow::for() に渡すか、コンテナに結びつけ直せば、config を書き換えずに済む
 */
final readonly class SchoolPeriods
{
    /**
     * @param  array<int, array{start: string, end: string}>  $periods  時限 => 開始・終了（'09:00' の形）
     * @param  int  $opensBeforeMinutes  授業開始の何分前から受け付けるか
     */
    public function __construct(
        public array $periods,
        public int $opensBeforeMinutes,
    ) {}

    // config/school.php から作る（形が違う時限は入れない。使おうとしたときに times() が例外にする）
    public static function fromConfig(): self
    {
        $periods = [];
        foreach ((array) config('school.periods', []) as $period => $times) {
            if (is_int($period) && is_array($times) && is_string($times['start'] ?? null) && is_string($times['end'] ?? null)) {
                $periods[$period] = ['start' => $times['start'], 'end' => $times['end']];
            }
        }

        return new self($periods, config()->integer('school.checkin.opens_before', 30));
    }

    /** @return array{start: string, end: string} */
    public function times(int $period): array
    {
        return $this->periods[$period] ?? throw new LogicException("{$period}限の時刻が config/school.php にありません。");
    }
}
