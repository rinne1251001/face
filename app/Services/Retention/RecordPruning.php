<?php

declare(strict_types=1);

namespace App\Services\Retention;

use App\Jobs\PruneExpiredRecords;
use App\Services\SchoolPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Psr\Clock\ClockInterface;

/**
 * 古い記録を1日1回消す（config/school.php の retention.prune）
 *   cron で schedule:run を動かせない環境でも消せるように、ふつうのリクエストをきっかけにする（TriggerRecordPruning）
 *   「最後に消し終えた日」をキャッシュに置き、cron の records:prune と共有する（同じ日に2回は消さない）
 *
 * いつ消すか（isDue()）
 *   ・授業の時間帯（1限の受付開始から run_after まで）は、どんなときも消さない
 *     （デプロイの cache:clear などで「最後に消し終えた日」が消えても、朝の受付の混雑と重ならないように）
 *   ・今日はまだ消し終えていない
 *   ・run_after の時刻を過ぎた（授業中の受付と重ならないように）。
 *     ただし、2日以上消し終えていない（または「最後に消し終えた日」がない）ときは、
 *     授業の時間帯の外なら、時刻にかかわらず消す（夕方にアクセスがない学校でも、朝の受付の前などに消せるように）
 *
 * どう消すか（mode）
 *   after_response … 返事を返したあと、同じ PHP のプロセスで（キューのワーカーはいらない）
 *   queue          … キューのジョブで（queue:work を常に動かせる環境向け）
 *   lazy           … きっかけのリクエストの中で、少しずつ（残りは次のきっかけで続ける）
 *   どの方法でも、同時に消すのは1か所だけ（PruneExpiredRecords は ShouldBeUnique）
 *
 * いまの時刻は、コンストラクタで受け取る時計（PSR-20 の ClockInterface）から取る
 *   リクエスト・ジョブ・コマンドの入口（maybeTrigger()・markDone()）で1回だけ取り、判定（isDue()・duringClasses()）には引数で渡す
 *   判定は引数の時刻だけで決まるので、テストでは時計を固定しなくても、時刻を渡して確かめられる
 */
final readonly class RecordPruning
{
    private const MARKER = 'retention:pruned_on'; // 最後に消し終えた日（Y-m-d）

    private int $classesFrom;  // 授業の時間帯の始まり（0時からの分。1限の受付開始：1限の開始 − checkin.opens_before）
    private int $classesUntil; // 授業の時間帯の終わり（0時からの分。この分からは消してよい。run_after と最後の時限の終わりの遅いほう）

    /**
     * @param  array{0: int, 1: int}  $lottery  [当たり, 回数]
     * @param  array<string, float>  $budgets  mode ごとの、1回に消し続けてよい秒数
     * @param  SchoolPeriods  $periods  時限の時刻（授業の時間帯を求めるため）
     * @param  ClockInterface  $clock  いまの時刻（テストでは、固定した時計を渡せる）
     */
    public function __construct(
        private CacheRepository $cache,
        private string $mode,
        private string $runAfter,
        private array $lottery,
        private array $budgets,
        SchoolPeriods $periods,
        private ClockInterface $clock,
    ) {
        $starts = array_map(self::minutes(...), array_column($periods->periods, 'start'));
        $ends = array_map(self::minutes(...), array_column($periods->periods, 'end'));
        $runAfterMinutes = self::minutes($runAfter);

        // 時限が1つも設定されていなければ、授業の時間帯はない（始まりと終わりを同じにする）
        // 時限の時刻を変えて、最後の時限の終わりが run_after より遅くなっても、授業中には消さないように、遅いほうまでにする
        $this->classesFrom = $starts === [] ? $runAfterMinutes : max(0, min($starts) - $periods->opensBeforeMinutes);
        $this->classesUntil = $ends === [] ? $runAfterMinutes : max($runAfterMinutes, max($ends) + 1); // 終わりの分（16:30）までは遅刻を受け付ける
    }

    // リクエストのたびに呼ぶ（くじに当たって、消す時期なら、mode に合わせて消し始める）
    //   いまの時刻は、くじに当たったときだけ、時計から1回取る
    public function maybeTrigger(): void
    {
        [$chances, $outOf] = $this->lottery;
        if ($outOf < 1 || random_int(1, $outOf) > $chances) {
            return;
        }
        if (! $this->isDue($this->now())) {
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
        // 授業の時間帯は、どんなときも消さない（「最後に消し終えた日」が消えていても。キャッシュを読む前に決める）
        if ($this->duringClasses($now)) {
            return false;
        }

        $last = $this->cache->get(self::MARKER);
        $today = $now->toDateString();
        if ($last === $today) {
            return false;
        }

        // 2日以上消し終えていない（または一度も消していない・印が消えた）なら、授業の時間帯の外なので、時刻にかかわらず消す
        if (! is_string($last) || $last < $now->subDay()->toDateString()) {
            return true;
        }

        return $now->format('H:i') >= $this->runAfter;
    }

    // 授業の時間帯（1限の受付開始から run_after まで）か。曜日・祝日にかかわらず、毎日この時間帯は消さない
    //   （休みの日かどうかを調べると、リクエストのたびに SQL が出るため。休みの日は、夕方か朝の受付の前に消す）
    public function duringClasses(CarbonImmutable $now): bool
    {
        $minute = $now->hour * 60 + $now->minute;

        return $minute >= $this->classesFrom && $minute < $this->classesUntil;
    }

    // '09:00' → 0時からの分（540）。'9:00' のように、時が1桁でもよい
    private static function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time, 2) + [1 => '0']);

        return $hour * 60 + $minute;
    }

    // 消し終えた（明日まで、リクエストからは消さない）。消し終えた日は、時計から取った今日
    public function markDone(): void
    {
        $this->cache->forever(self::MARKER, $this->now()->toDateString());
    }

    // いまの時刻（入口で1回だけ呼ぶ）
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }
}