<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Services\PastYearTrends;
use Illuminate\Console\Command;

/**
 * 終わった年度の、生徒ごとの月別の出席率などを数えておく（生徒の分析の「推移が似ている卒業生・退学生」で使う。PastYearTrends）
 *   cron で schedule:run を動かせる環境では、毎日 1:00 に動く（routes/console.php）。もう数えてある年度は飛ばすので、ふだんはすぐに終わる
 *   この集計を入れたあと、はじめの1回は手で動かす（それまでの年度の分を、まとめて数える。生徒840人・5年度分で1分ほど）
 *   使い方：php artisan attendance:past-trends（--fresh で、もう数えてある年度も数え直す）
 */
final class BuildPastTrends extends Command
{
    protected $signature = 'attendance:past-trends {--fresh : もう数えてある年度も、すべて数え直す}';

    protected $description = '終わった年度の月別の出席率などを数えておく（分析の「推移が似ている卒業生・退学生」）';

    public function handle(PastYearTrends $trends): int
    {
        $built = 0;
        $trends->refresh(fresh: (bool) $this->option('fresh'), onBuilt: function (AcademicYear $year, int $grade, int $students) use (&$built): void {
            $this->line("{$year->label} {$grade}年（{$students}人）を数えました。");
            $built++;
        });
        $this->info($built === 0 ? '数え直す年度はありませんでした。' : '終わった年度の集計が終わりました。');

        return self::SUCCESS;
    }
}
