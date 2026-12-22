<?php

declare(strict_types=1);

namespace App\Services\Face;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * 照合ログの集計（顔写真の一覧の「成功率」と、そっくり一覧の件数・回数）
 *   照合ログは1年分で何十万件にもなるので、開くたびに全部を数えず、終わった日の分は日ごとに集計しておく
 *     match_log_daily_students … 生徒ごとの、照合の回数と本人と認めた回数
 *     match_log_daily_pairs    … 1位と2位の組み合わせごとの、そっくりの照合の回数
 *   集計していない日（今日と、まだ追いついていない日）の分は、照合ログから数えて足す
 *     なので、集計を1度もしていなくても、途中でも、画面に出る数字は同じ（集計が進むほど速くなるだけ）
 *
 * 集計を進めるところ（refresh()。どこから呼んでも、同じ日を2回数えることはない）
 *   ・毎晩の match-logs:aggregate（routes/console.php）と、古い記録を消すとき（RecordPruner）
 *   ・cron がない環境でも進むように、一覧を開いたときも、数日分だけ（VIEW_DAYS）
 *   はじめて使うとき（1年分がまだない）は、php artisan match-logs:aggregate を1回動かす
 *
 * しきい値（config/face.php の threshold・margin）を変えたら、前の集計は使わず、最初から集計し直す
 * 日は、照合ログの created_at（サーバーに届いた時刻）で分ける（画面の年度の絞り込みと同じ）
 */
final readonly class MatchLogStats
{
    public const STUDENTS = 'match_log_daily_students';

    public const PAIRS = 'match_log_daily_pairs';

    private const STATE = 'match_log_stats_state';

    private const VIEW_DAYS = 7; // 画面を開いたときに集計を進める日数の上限

    // 0時を過ぎてから、前の日を集計し始めるまで待つ時間（分）。日付が変わる直前に始まった受付が、まだ確定していないことがあるため
    private const SETTLE_MINUTES = 10;

    private const INSERT_CHUNK = 500;

    public function __construct(
        private ClockInterface $clock,
        private float $threshold, // 1位の類似度がこれ以上なら「似ている」（config/face.php の threshold）
        private float $margin,    // 1位と2位の差がこれより小さければ「そっくり」（同じく margin）
    ) {}

    /**
     * 終わった日を、古いほうから1日ずつ集計する（1日分が1つのトランザクション）
     *
     * @param  int|null  $maxDays  進める日数の上限（null なら、昨日まで全部）
     * @param  float|null  $budgetSeconds  続けてよい秒数（null なら、区切らない）
     * @return bool 昨日の分まで集計し終えたか
     */
    public function refresh(?int $maxDays = null, ?float $budgetSeconds = null): bool
    {
        $deadline = $budgetSeconds === null ? null : microtime(true) + $budgetSeconds;
        // 集計してよい最後の日（SETTLE_MINUTES 分前の時刻の、前の日）
        $last = CarbonImmutable::instance($this->clock->now())->subMinutes(self::SETTLE_MINUTES)->startOfDay()->subDay();

        for ($days = 0; $maxDays === null || $days < $maxDays; $days++) {
            if (! $this->aggregateNextDay($last)) {
                return true;
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
        }

        return $this->aggregatedUntil() === $last->toDateString();
    }

    // 画面を開いたとき（ふだんは、昨日の分が集計済みなので、集計した日を1回読むだけ）
    public function catchUp(): void
    {
        $this->refresh(self::VIEW_DAYS);
    }

    // 集計を消して、最初からやり直せるようにする
    public function reset(): void
    {
        DB::transaction(function (): void {
            DB::table(self::STATE)->lockForUpdate()->get();
            $this->clear();
        });
    }

    /**
     * 照合ログの保持期間を過ぎた日の集計を消す（照合ログと同じ日数。RecordPruner）
     */
    public function pruneBefore(CarbonInterface $day): void
    {
        foreach ([self::STUDENTS, self::PAIRS] as $table) {
            DB::table($table)->where('date', '<', $day->toDateString())->delete();
        }
    }

    /**
     * 生徒ごとの、照合の回数（total）と本人と認めた回数（accepted）。照合の記録がない生徒の行はない
     *   なりすましで断った照合は数えない
     *
     * @param  list<int>|null  $studentIds  この生徒たちだけ（null なら全員）
     */
    public function students(?array $studentIds = null): Builder
    {
        $liveFrom = $this->liveFrom(); // 1回だけ読む（liveLogs() にも同じ日を渡す。別々に読むと、間に集計が進んだとき、その日が抜ける）
        $daily = DB::table(self::STUDENTS)
            ->where('date', '<', $liveFrom?->toDateString() ?? '1970-01-01')
            ->when($studentIds !== null, static fn (Builder $q): Builder => $q->whereIn('student_id', $studentIds ?? []))
            ->select(['student_id', 'total', 'accepted']);
        $live = $this->liveLogs($liveFrom)
            ->whereNotNull('student_id')
            ->when($studentIds !== null, static fn (Builder $q): Builder => $q->whereIn('student_id', $studentIds ?? []))
            ->where('spoof', false)
            ->groupBy('student_id')
            ->selectRaw('student_id, count(*) as total, sum(case when accepted then 1 else 0 end) as accepted');

        return DB::query()->fromSub($daily->unionAll($live), 'days')
            ->groupBy('student_id')
            ->selectRaw('student_id, sum(total) as total, sum(accepted) as accepted');
    }

    /**
     * 組み合わせごと・日ごとの、そっくりの照合の回数（high・low）。$from 以上 $until 未満の日
     *   列は pair_key・first_id（①）・second_id（②）・high・low。どちらも 0 の行はない
     */
    public function pairs(CarbonInterface $from, CarbonInterface $until): Builder
    {
        $liveFrom = $this->liveFrom(); // 1回だけ読む（students() と同じ）
        $daily = DB::table(self::PAIRS)
            ->where('date', '>=', $from->toDateString())
            ->where('date', '<', $until->toDateString())
            ->where('date', '<', $liveFrom?->toDateString() ?? '1970-01-01')
            ->select(['pair_key', 'first_id', 'second_id', 'high', 'low']);
        $live = $this->groupPairs($this->liveLogs($liveFrom)->where('created_at', '>=', $from)->where('created_at', '<', $until));

        return DB::query()->fromSub($daily->unionAll($live), 'pairs');
    }

    /**
     * 選択肢ごとの、件数と①の人数（high … そっくり ／ low … だれにも似ていない ／ all … 両方）
     *
     * @return array{high: array{logs: int, students: int}, low: array{logs: int, students: int}, all: array{logs: int, students: int}}
     */
    public function lookalikeCounts(CarbonInterface $from, CarbonInterface $until): array
    {
        $row = $this->pairs($from, $until)->selectRaw(
            'sum(high) as high_logs, count(distinct case when high > 0 then first_id end) as high_students,'
            .' sum(low) as low_logs, count(distinct case when low > 0 then first_id end) as low_students,'
            .' count(distinct first_id) as all_students',
        )->first();
        $int = static fn (string $column): int => is_numeric($row->{$column} ?? null) ? (int) $row->{$column} : 0;

        return [
            'high' => ['logs' => $int('high_logs'), 'students' => $int('high_students')],
            'low' => ['logs' => $int('low_logs'), 'students' => $int('low_students')],
            'all' => ['logs' => $int('high_logs') + $int('low_logs'), 'students' => $int('all_students')],
        ];
    }

    /**
     * 次の1日を集計する。集計する日がなければ false
     *   集計した日の行（1行だけ）をロックするので、同時に呼ばれても、1日ずつ順番に進む
     */
    private function aggregateNextDay(CarbonImmutable $last): bool
    {
        if ($this->aggregatedUntil() === $last->toDateString()) {
            return false; // ふだんはここで終わる（ロックしない）
        }

        return DB::transaction(function () use ($last): bool {
            // 行がなければ作ってからロックする（まだ1日も集計していないことを表す日にしておく）
            DB::table(self::STATE)->insertOrIgnore(['id' => 1, 'aggregated_until' => '1970-01-01', ...$this->settings()]);
            $state = DB::table(self::STATE)->where('id', 1)->lockForUpdate()->first();
            if ($state === null || ! $this->sameSettings($state)) {
                $this->clear();
                DB::table(self::STATE)->insert(['id' => 1, 'aggregated_until' => '1970-01-01', ...$this->settings()]);
                $until = CarbonImmutable::parse('1970-01-01');
            } else {
                $until = self::dayOf($state->aggregated_until);
            }

            $from = $until->addDay();
            if ($from->greaterThan($last)) {
                return false;
            }

            // 照合ログがない日（休みの日・はじめての集計の前）は飛ばす
            $next = DB::table('match_logs')->where('created_at', '>=', $from)->min('created_at');
            $day = is_string($next) ? CarbonImmutable::parse($next)->startOfDay() : null;
            if ($day === null || $day->greaterThan($last)) {
                $day = $last;
            } else {
                $this->aggregate($day);
            }
            DB::table(self::STATE)->where('id', 1)->update(['aggregated_until' => $day->toDateString()]);

            return true;
        });
    }

    // 1日分を集計して入れる（INSERT … SELECT にしない：照合ログの行をロックして、受付の INSERT を待たせることがあるため）
    private function aggregate(CarbonImmutable $day): void
    {
        $date = $day->toDateString();
        $logs = static fn (): Builder => DB::table('match_logs')->where('created_at', '>=', $day)->where('created_at', '<', $day->addDay());

        $students = $logs()
            ->whereNotNull('student_id')
            ->where('spoof', false)
            ->groupBy('student_id')
            ->selectRaw('student_id, count(*) as total, sum(case when accepted then 1 else 0 end) as accepted')
            ->get();
        $pairs = $this->groupPairs($logs())->get();

        foreach ([self::STUDENTS => $students, self::PAIRS => $pairs] as $table => $rows) {
            DB::table($table)->where('date', $date)->delete();
            foreach ($rows->chunk(self::INSERT_CHUNK) as $chunk) {
                DB::table($table)->insert($chunk->map(static fn (object $row): array => ['date' => $date] + get_object_vars($row))->values()->all());
            }
        }
    }

    // 照合ログを、1位・2位の組み合わせごとにまとめる（そっくりの照合だけ。条件は FaceSampleController::lookalikes() の一覧と同じ）
    private function groupPairs(Builder $logs): Builder
    {
        $high = 'similarity >= ? and margin is not null and margin < ?';

        return $logs
            ->whereNotNull('student_id')
            ->where(fn (Builder $w): Builder => $w
                ->where(fn (Builder $w): Builder => $w
                    ->where('similarity', '>=', $this->threshold)
                    ->whereNotNull('margin')
                    ->where('margin', '<', $this->margin))
                ->orWhere('similarity', '<', $this->threshold))
            ->groupBy('pair_key', 'student_id', 'second_student_id')
            ->selectRaw(
                "coalesce(pair_key, '') as pair_key, student_id as first_id, second_student_id as second_id,"
                ." sum(case when {$high} then 1 else 0 end) as high, sum(case when similarity < ? then 1 else 0 end) as low",
                [$this->threshold, $this->margin, $this->threshold],
            );
    }

    // まだ集計していない日の照合ログ（$from は liveFrom() の値。日ごとの集計を読むときと、同じ値を渡す）
    private function liveLogs(?CarbonImmutable $from): Builder
    {
        return DB::table('match_logs')->when($from !== null, static fn (Builder $q): Builder => $q->where('created_at', '>=', $from));
    }

    // この日から後は、照合ログから数える（null なら、使える集計がないので、全部）
    private function liveFrom(): ?CarbonImmutable
    {
        $until = $this->aggregatedUntil();

        return $until === null ? null : CarbonImmutable::parse($until)->addDay();
    }

    // 集計し終えた最後の日（いまのしきい値での集計がなければ null）
    private function aggregatedUntil(): ?string
    {
        $state = DB::table(self::STATE)->where('id', 1)->first();

        return $state === null || ! $this->sameSettings($state) ? null : self::dayOf($state->aggregated_until)->toDateString();
    }

    private function clear(): void
    {
        foreach ([self::STUDENTS, self::PAIRS, self::STATE] as $table) {
            DB::table($table)->delete();
        }
    }

    /** @return array{threshold: string, margin: string} 集計したときのしきい値（比べやすいように、文字にして入れる） */
    private function settings(): array
    {
        return ['threshold' => sprintf('%.6F', $this->threshold), 'margin' => sprintf('%.6F', $this->margin)];
    }

    private function sameSettings(object $state): bool
    {
        return array_intersect_key(get_object_vars($state), $this->settings()) === $this->settings();
    }

    private static function dayOf(mixed $date): CarbonImmutable
    {
        return CarbonImmutable::parse(is_string($date) ? $date : '1970-01-01')->startOfDay();
    }
}
