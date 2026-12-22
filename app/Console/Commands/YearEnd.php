<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Roster\ApplyYearEnd;
use Illuminate\Console\Command;

/**
 * 年度が終わって、卒業・退学した生徒を停止し、続けない教師の「ログイン可」を外す（年度更新で決めておいた日になった人だけ）
 *   cron で schedule:run を動かせる環境では、毎日 3:00 に動く（routes/console.php）。何回動かしても、結果は同じ
 *   使い方：php artisan roster:year-end
 */
final class YearEnd extends Command
{
    protected $signature = 'roster:year-end';

    protected $description = '年度が終わって、卒業・退学した生徒を停止し、続けない教師のログインを止める（決めておいた日になった人だけ）';

    public function handle(ApplyYearEnd $yearEnd): int
    {
        ['students' => $students, 'teachers' => $teachers] = $yearEnd->handle();

        $this->info($students + $teachers === 0
            ? '今日までに停止する生徒・教師はいません。'
            : "生徒{$students}人を停止し、教師{$teachers}人をログインできない設定にしました。");

        return self::SUCCESS;
    }
}
