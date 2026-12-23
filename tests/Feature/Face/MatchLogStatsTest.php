<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Face\MatchLogStats;
use App\Services\Retention\RecordPruner;
use Carbon\CarbonImmutable;
use Database\Factories\MatchLogFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 照合ログの日ごとの集計（MatchLogStats）
 *   集計していないとき・途中まで・昨日の分まで、のどれでも、照合ログから数えたのと同じ数になる
 */
class MatchLogStatsTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Student $a;

    private Student $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool(); // 2026-12-16 08:35
        [$this->a, $this->b] = [$this->studentOf(), $this->studentOf()];

        // 12/10 に本人1回・そっくり1回、12/14 にそっくり（①と②が逆）と該当なし、今日に本人1回・そっくり1回
        $this->log('2026-12-10 09:00', $this->a);
        $this->log('2026-12-10 09:01', $this->a, $this->b);
        $this->log('2026-12-14 09:00', $this->b, $this->a);
        MatchLogFactory::new()->rejected()->at(CarbonImmutable::parse('2026-12-14 10:00'))->create(['student_id' => $this->a->id]);
        $this->log('2026-12-16 08:31', $this->a);
        $this->log('2026-12-16 08:32', $this->a, $this->b);
    }

    // 数えている途中で、別のリクエストが集計を進めても、1日分が抜けたり、2回数えたりしない
    public function test_totals_do_not_change_when_aggregation_advances_while_counting(): void
    {
        $advance = true;
        DB::listen(function (QueryExecuted $query) use (&$advance): void {
            if ($advance && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'match_log_stats_state')) {
                $advance = false; // 「どこまで集計したか」を読んだ直後に、別のリクエストが集計を終えた
                app(MatchLogStats::class)->refresh();
            }
        });

        $students = $this->stats()->students()->get()->sum('total');
        $this->assertFalse($advance);
        $this->stats()->reset();
        $advance = true;
        $pairs = $this->stats()->pairs(CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2027-04-01'))->selectRaw('sum(high) as high, sum(low) as low')->first();
        $this->assertFalse($advance);

        $this->assertSame([6, 3, 1], [(int) $students, (int) $pairs?->high, (int) $pairs?->low]);
    }

    public function test_totals_are_the_same_before_during_and_after_aggregation(): void
    {
        $this->assertTotals();
        $this->assertSame(0, DB::table(MatchLogStats::STUDENTS)->count());

        $this->stats()->refresh(maxDays: 1);
        $this->assertSame(['2026-12-10'], DB::table(MatchLogStats::STUDENTS)->distinct()->pluck('date')->all());
        $this->assertTotals();

        $this->assertTrue($this->stats()->refresh());
        $this->assertSame('2026-12-14', DB::table(MatchLogStats::STUDENTS)->max('date')); // 今日の分は集計しない
        $this->assertTotals();

        $this->assertTrue($this->stats()->refresh()); // もう一度動かしても、2回数えない
        $this->assertTotals();
    }

    // しきい値を変えたら、前のしきい値での集計は使わない
    public function test_changed_threshold_discards_old_aggregates(): void
    {
        $this->stats()->refresh();
        config(['face.margin' => 0.0]); // 差が 0 より小さい照合はないので、そっくりは 0 件になる

        $this->assertSame(0, $this->stats()->lookalikeCounts($this->yearStart(), $this->yearEnd())['high']['logs']);
        $this->stats()->refresh();
        $this->assertSame(0, $this->stats()->lookalikeCounts($this->yearStart(), $this->yearEnd())['high']['logs']);
        $this->assertSame(0, (int) DB::table(MatchLogStats::PAIRS)->sum('high'));
    }

    // 生徒を消すと、その生徒の集計もなくなる（照合ログがある生徒は削除できないので、照合ログが消えたあとで消す）
    public function test_deleted_student_disappears_from_aggregates(): void
    {
        $this->stats()->refresh();
        MatchLog::query()->where('student_id', $this->b->id)->delete();
        $this->b->delete();

        $this->assertSame([$this->a->id], $this->stats()->students()->pluck('student_id')->map(fn (mixed $id): int => (int) $id)->all());
        $this->assertSame(2, $this->stats()->lookalikeCounts($this->yearStart(), $this->yearEnd())['high']['logs']);
        $this->assertSame(2, MatchLog::query()->whereNotNull('student_id')->where('similarity', '>=', 0.75)->where('margin', '<', 0.05)->count());
    }

    // 保持期間（365日）を過ぎた日の集計は、照合ログと一緒に消える
    public function test_aggregates_are_pruned_with_the_logs(): void
    {
        $this->stats()->refresh();
        $this->travelTo(CarbonImmutable::parse('2027-12-13 18:00', config('app.timezone')));

        $this->assertTrue(app(RecordPruner::class)->run());

        $this->assertSame('2026-12-14', DB::table(MatchLogStats::STUDENTS)->min('date'));
        $this->assertSame(4, MatchLog::query()->count()); // 12/10 の2件が消えた
    }

    private function assertTotals(): void
    {
        $students = $this->stats()->students()->get()->mapWithKeys(fn (object $row): array => [(int) $row->student_id => [(int) $row->total, (int) $row->accepted]])->all();
        ksort($students);
        $this->assertSame([$this->a->id => [5, 2], $this->b->id => [1, 0]], $students);
        $this->assertSame([
            'high' => ['logs' => 3, 'students' => 2],
            'low' => ['logs' => 1, 'students' => 1],
            'all' => ['logs' => 4, 'students' => 2],
        ], $this->stats()->lookalikeCounts($this->yearStart(), $this->yearEnd()));
        // 組み合わせの回数（①と②が入れ替わっても同じ組み合わせ）
        $pair = (string) MatchLog::pairKeyOf($this->a->id, $this->b->id);
        $this->assertSame(3, (int) $this->stats()->pairs($this->yearStart(), $this->yearEnd())->where('pair_key', $pair)->sum('high'));
    }

    private function log(string $at, Student $first, ?Student $second = null): void
    {
        $factory = MatchLogFactory::new()->at(CarbonImmutable::parse($at));
        ($second === null ? $factory : $factory->lookalike())->create(['student_id' => $first->id, 'second_student_id' => $second?->id]);
    }

    private function stats(): MatchLogStats
    {
        return app(MatchLogStats::class);
    }

    private function yearStart(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-04-01');
    }

    private function yearEnd(): CarbonImmutable
    {
        return CarbonImmutable::parse('2027-04-01');
    }
}
