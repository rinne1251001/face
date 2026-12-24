<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Roster\ApplyYearEnd;
use App\Services\PastYearTrends;
use App\Services\Retention\RecordPruner;
use App\Services\Retention\RecordPruning;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 保持期間を過ぎた記録を消す（RecordPruning が、config/school.php の retention.prune.mode に合わせて投げる）
 *   after_response … 返事を返したあと、同じ PHP のプロセスで動く
 *   queue          … キューのワーカー（queue:work）が動かす
 *   lazy           … きっかけのリクエストの中で動く（sync）
 *   cron がない環境では、1日1回動くものがこのジョブしかないので、年度が終わった生徒・教師の停止（ApplyYearEnd）も、ここで先に呼ぶ
 *     （cron がある環境では、roster:year-end が動く。何回呼んでも結果は同じ）
 *     消し終えたら、残りの時間で、終わった年度の推移の集計（PastYearTrends。cron なら attendance:past-trends）も進める
 *   同時に動くのは1つだけ（ShouldBeUnique。終わるまで次は入らない）
 *   時間（budgetSeconds）を使い切ったら、そこでやめる。「消し終えた日」は入れないので、次のきっかけで続きをする
 */
final class PruneExpiredRecords implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 900; // 動いている途中でプロセスが落ちても、15分たてば次を入れられる

    public function __construct(public readonly ?float $budgetSeconds = null) {}

    public function uniqueId(): string
    {
        return 'retention-prune';
    }

    public function handle(ApplyYearEnd $yearEnd, RecordPruner $pruner, PastYearTrends $trends, RecordPruning $pruning): void
    {
        $startedAt = microtime(true);
        $yearEnd->handle();

        if (! $pruner->run($this->budgetSeconds)) {
            return;
        }
        $left = $this->budgetSeconds === null ? null : max(0.0, $this->budgetSeconds - (microtime(true) - $startedAt));
        if ($trends->refresh($left)) {
            $pruning->markDone(); // 消し終えた日は、RecordPruning が時計（ClockInterface）から取る
        }
    }
}
