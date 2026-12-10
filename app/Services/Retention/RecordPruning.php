<?php

declare(strict_types=1);

namespace App\Services\Retention;

use App\Jobs\PruneExpiredRecords;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * 古い記録を1日1回消す（config/school.php の retention.prune）
 *   cron で schedule:run を動かせない環境でも消せるように、ふつうのリクエストをきっかけにする（TriggerRecordPruning）
 *   「最後に消し終えた日」をキャッシュに置き、cron の records:prune と共有する（同じ日に2回は消さない）
 *
 * いつ消すか（isDue()）
 *   ・今日はまだ消し終えていない
 *   ・run_after の時刻を過ぎた（授業中の受付と重ならないように）。
 *     ただし、2日以上消し終えていないときは、時刻にかかわらず消す
 *
 * どう消すか（mode）
 *   after_response … 返事を返したあと、同じ PHP のプロセスで（キューのワーカーはいらない）
 *   queue          … キューのジョブで（queue:work を常に動かせる環境向け）
 *   lazy           … きっかけのリクエストの中で、少しずつ（残りは次のきっかけで続ける）
 *   どの方法でも、同時に消すのは1か所だけ（PruneExpiredRecords は ShouldBeUnique）
 */
final readonly class RecordPruning
{
    private const MARKER = 'retention:pruned_on'; // 最後に消し終えた日（Y-m-d）

    /**
     * @param  array{0: int, 1: int}  $lottery  [当たり, 回数]
     * @param  array<string, float>  $budgets  mode ごとの、1回に消し続けてよい秒数
     */
    public function __construct(
        private CacheRepository $cache,
        private string $mode,
        private string $runAfter,
        private array $lottery,
        private array $budgets,
    ) {}

    // リクエストのたびに呼ぶ（くじに当たって、消す時期なら、mode に合わせて消し始める）
    public function maybeTrigger(CarbonImmutable $now): void
    {
        [$chances, $outOf] = $this->lottery;
        if ($outOf < 1 || random_int(1, $outOf) > $chances) {
            return;
        }
        if (! $this->isDue($now)) {
            return;
        }

        // PendingDispatch は、文の終わりで捨てられたときに送られる（なので変数に入れない）
        $budget = $this->budgets[$this->mode] ?? null;
        if ($this->mode === 'queue') {
            PruneExpiredRecords::dispatch($budget);
        } elseif ($this->mode === 'lazy') {
            // リクエストの中で消す（失敗しても、きっかけのリクエストはエラーにしない）
            rescue(static function () use ($budget): void {
                PruneExpiredRecords::dispatch($budget)->onConnection('sync');
            }, report: true);
        } else {
            // 返事を返したあとで消す（失敗しても、Laravel が記録するだけで、きっかけのリクエストには影響しない）
            PruneExpiredRecords::dispatch($budget)->afterResponse();
        }
    }

    public function isDue(CarbonImmutable $now): bool
    {
        $last = $this->cache->get(self::MARKER);
        $today = $now->toDateString();
        if ($last === $today) {
            return false;
        }

        // 2日以上消し終えていない（または一度も消していない）なら、時刻にかかわらず消す
        if (! is_string($last) || $last < $now->subDay()->toDateString()) {
            return true;
        }

        return $now->format('H:i') >= $this->runAfter;
    }

    // 消し終えた（明日まで、リクエストからは消さない）
    public function markDone(CarbonImmutable $now): void
    {
        $this->cache->forever(self::MARKER, $now->toDateString());
    }
}