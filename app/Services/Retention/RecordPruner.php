<?php

declare(strict_types=1);

namespace App\Services\Retention;

use App\Services\Face\MatchLogStats;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Events\ModelsPruned;
use Psr\Clock\ClockInterface;

/**
 * 保持期間を過ぎた記録を消す（各モデルの prunable() が「消してよい行」を決める）
 *   php artisan model:prune と同じことを、時間を区切ってできるようにしたもの
 *   ・MassPrunable（照合ログ・タッチの記録・使い捨ての値・送られた特徴量）… chunk 行ずつ DELETE する
 *   ・Prunable（顔写真）… 1行ずつ prune() する（画像のファイルも消え、照合の版も上がる）
 *   照合ログの日ごとの集計（MatchLogStats）も、ここで進めて、照合ログと同じ保持期間で消す（cron がない環境でも、1日1回は進むように）
 *   行ではないもの … データベースに行がない顔写真のファイル（OrphanFaceImages）・期限が切れたキャッシュ（ExpiredCache）も、最後に消す
 *   時間（$budgetSeconds 秒）を使い切ったら、そこでやめる。残りは次に呼ばれたときに続ける
 */
final readonly class RecordPruner
{
    /**
     * @param  list<class-string<Model>>  $models  消す対象のモデル（Prunable か MassPrunable を使うもの）
     */
    public function __construct(
        private array $models,
        private int $chunk,
        private MatchLogStats $matchLogStats,
        private ClockInterface $clock,
        private int $matchLogDays, // 照合ログを残す日数（config/school.php の retention.match_logs_days）
        private OrphanFaceImages $orphanImages,
        private ExpiredCache $expiredCache,
    ) {}

    /**
     * @param  float|null  $budgetSeconds  消し続けてよい秒数（null なら、すべて消し終えるまで）
     * @return bool すべて消し終えたか（false なら時間切れで、まだ残っているかもしれない）
     */
    public function run(?float $budgetSeconds = null): bool
    {
        $deadline = $budgetSeconds === null ? null : microtime(true) + $budgetSeconds;

        // 照合ログの集計を昨日の分まで進め、保持期間を過ぎた日の集計を消す
        $today = CarbonImmutable::instance($this->clock->now())->startOfDay();
        $this->matchLogStats->pruneBefore($today->subDays($this->matchLogDays));
        if (! $this->matchLogStats->refresh(budgetSeconds: $budgetSeconds)) {
            return false;
        }

        foreach ($this->models as $class) {
            $traits = class_uses_recursive($class);
            $done = match (true) {
                in_array(MassPrunable::class, $traits, true) => $this->massPrune($class, $deadline),
                in_array(Prunable::class, $traits, true) => $this->pruneEach($class, $deadline),
                default => true,
            };
            if (! $done) {
                return false;
            }
        }

        // 顔写真の行を消し終えたあとで調べる
        return $this->orphanImages->prune($deadline) && $this->expiredCache->prune($deadline);
    }

    /**
     * まとめて DELETE する（chunk 行ずつ。LIMIT 付きの DELETE は、Laravel が DB ごとの書き方にする）
     *
     * @param  class-string<Model>  $class
     */
    private function massPrune(string $class, ?float $deadline): bool
    {
        $total = 0;

        do {
            $deleted = self::expiredRows($class)?->limit($this->chunk)->delete();
            $count = is_int($deleted) ? $deleted : 0;
            $total += $count;
            if ($count > 0) {
                event(new ModelsPruned($class, $total));
            }
            if ($count > 0 && self::expired($deadline)) {
                return false;
            }
        } while ($count > 0);

        return true;
    }

    /**
     * 1行ずつ prune() する（pruning() で画像のファイルを消し、observer も動く）
     *
     * @param  class-string<Model>  $class
     */
    private function pruneEach(string $class, ?float $deadline): bool
    {
        $total = 0;

        do {
            $rows = self::expiredRows($class)?->limit($this->chunk)->get() ?? new Collection;
            foreach ($rows as $row) {
                if (method_exists($row, 'prune')) {
                    $row->prune(); // Prunable の prune()（pruning() → delete()）
                }
            }
            $total += $rows->count();
            if ($rows->isNotEmpty()) {
                event(new ModelsPruned($class, $total));
            }
            if ($rows->isNotEmpty() && self::expired($deadline)) {
                return false;
            }
        } while ($rows->count() === $this->chunk);

        return true;
    }

    /**
     * 保持期間を過ぎた行のクエリ（モデルの prunable()。毎回作り直す。なければ null）
     *
     * @param  class-string<Model>  $class
     * @return Builder<Model>|null
     */
    private static function expiredRows(string $class): ?Builder
    {
        $model = new $class;
        $query = method_exists($model, 'prunable') ? $model->prunable() : null;

        return $query instanceof Builder ? $query : null;
    }

    private static function expired(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }
}
