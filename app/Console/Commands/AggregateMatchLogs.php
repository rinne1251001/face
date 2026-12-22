<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Face\MatchLogStats;
use Illuminate\Console\Command;

/**
 * 照合ログを、日ごとに集計する（昨日の分まで。顔写真の一覧の成功率・そっくり一覧の件数で使う。MatchLogStats）
 *   cron で schedule:run を動かせる環境では、毎日 0:30 に動く（routes/console.php）
 *   この集計を入れたあと、はじめの1回は手で動かす（それまでの照合ログの分を、まとめて集計する）
 *   使い方：php artisan match-logs:aggregate（--fresh で、集計を消して最初からやり直す）
 */
final class AggregateMatchLogs extends Command
{
    protected $signature = 'match-logs:aggregate {--fresh : 集計を消して、最初からやり直す}';

    protected $description = '照合ログを日ごとに集計する（顔写真の一覧の成功率・そっくり一覧の件数）';

    public function handle(MatchLogStats $stats): int
    {
        if ($this->option('fresh')) {
            $stats->reset();
        }
        $stats->refresh();
        $this->info('照合ログを、昨日の分まで集計しました。');

        return self::SUCCESS;
    }
}
