<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\CardRead;
use App\Models\CheckinEmbedding;
use App\Models\StudentCard;
use App\Services\Face\ReplayGuard;
use Carbon\CarbonImmutable;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use Tests\TestCase;

/**
 * 「いま」を使う判定（保持期間を過ぎた行・使い回しを比べる範囲）は、受付と同じ時計（ClockInterface）から取る
 *   時計を差し替えれば、Carbon の時刻（travelTo）を動かさなくても、その時刻で判定される
 */
class ClockedQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_prunable_rows_follow_the_injected_clock(): void
    {
        $student = StudentFactory::new()->create();
        $card = StudentCard::query()->create(['student_id' => $student->id, 'idm' => '0123456789ABCDEF', 'is_active' => true]);
        $read = CardRead::query()->create(['student_card_id' => $card->id, 'student_id' => $student->id]);
        $read->forceFill(['created_at' => CarbonImmutable::parse('2026-01-01 09:00')])->save();

        $this->useClock('2026-02-01 09:00'); // 31日後：まだ消さない（card_reads_days は 90 日）
        $this->assertSame(0, (new CardRead)->prunable()->count());

        $this->useClock('2026-06-01 09:00'); // 151日後：消してよい
        $this->assertSame(1, (new CardRead)->prunable()->count());
    }

    public function test_replay_window_follows_the_injected_clock(): void
    {
        config(['face.replay.window_days' => 30]);
        $student = StudentFactory::new()->create();
        $vector = [0.6, 0.8];

        app(ReplayGuard::class)->remember($student->id, $vector, (string) Str::uuid(), null);
        CheckinEmbedding::query()->update(['created_at' => '2026-01-01 09:00:00']);

        $this->useClock('2026-01-10 09:00');
        $this->assertTrue(app(ReplayGuard::class)->isReplay($student->id, $vector, (string) Str::uuid()));

        $this->useClock('2026-03-01 09:00'); // window_days（30日）より前の送信とは比べない
        $this->assertFalse(app(ReplayGuard::class)->isReplay($student->id, $vector, (string) Str::uuid()));
    }

    private function useClock(string $at): void
    {
        $now = CarbonImmutable::parse($at, config('app.timezone'));
        $this->app->instance(ClockInterface::class, new class($now) implements ClockInterface
        {
            public function __construct(private CarbonImmutable $now) {}

            public function now(): CarbonImmutable
            {
                return $this->now;
            }
        });
    }
}
