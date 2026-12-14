<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Retention\RecordPruner;
use App\Services\Retention\RecordPruning;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * 保持期間を過ぎた記録を、すべて消す（config/school.php の retention）
 *   cron で schedule:run を動かせる環境では、毎日 3:10 に動く（routes/console.php）
 *   消し終えたら「消し終えた日」を入れるので、その日はリクエストをきっかけにしては消さない（RecordPruning）
 *   使い方：php artisan records:prune（--budget=秒 で、時間を区切って消す）
 */
final class PruneRecords extends Command
{
    protected $signature = 'records:prune {--budget= : 消し続けてよい秒数（省くと、すべて消し終えるまで）}';

    protected $description = '保持期間を過ぎた記録（照合ログ・タッチの記録・顔写真など）を消す';

    public function handle(RecordPruner $pruner, RecordPruning $pruning): int
    {
        $budget = $this->option('budget');
        $done = $pruner->run(is_numeric($budget) ? (float) $budget : null);

        if ($done) {
            $pruning->markDone(CarbonImmutable::now());
            $this->info('保持期間を過ぎた記録を消しました。');
        } else {
            $this->warn('時間内に消し終わりませんでした。残りは次に消します。');
        }

        return self::SUCCESS;
    }
}