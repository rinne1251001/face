<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Retention\RecordPruner;
use App\Services\Retention\RecordPruning;
use Carbon\CarbonImmutable;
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
 *   同時に動くのは1つだけ（ShouldBeUnique。終わるまで次は入らない）
 *   時間（budgetSeconds）を使い切ったら、そこでやめる。「消し終えた日」は入れないので、次のきっかけで続きを消す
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

    public function handle(RecordPruner $pruner, RecordPruning $pruning): void
    {
        if ($pruner->run($this->budgetSeconds)) {
            $pruning->markDone(CarbonImmutable::now());
        }
    }
}