<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\AcademicYear;
use App\Models\Camera;
use App\Models\CardRead;
use App\Models\CheckinEmbedding;
use App\Models\StudentCard;
use App\Services\Face\ReplayGuard;
use Carbon\CarbonImmutable;
use Database\Factories\AcademicYearFactory;
use Database\Factories\ClassroomFactory;
use Database\Factories\StudentFactory;
use Database\Factories\SubjectFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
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

    // 今年度・読み取り専用の年度・停止した時刻・一時停止した時刻も、同じ時計で決まる
    public function test_year_and_model_timestamps_follow_the_injected_clock(): void
    {
        AcademicYearFactory::new()->create(['year' => 2026]);
        AcademicYearFactory::new()->create(['year' => 2027]);
        $student = StudentFactory::new()->create();
        $camera = Camera::query()->create(['classroom_id' => ClassroomFactory::new()->create()->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);

        $this->useClock('2027-03-31 23:59:59');
        $this->assertSame(2026, AcademicYear::current()?->year);
        $this->assertSame(0, AcademicYear::locked()->count());

        $this->useClock('2027-04-01 00:00:00');
        $this->assertSame(2027, AcademicYear::current()?->year);
        $this->assertSame([2026], AcademicYear::locked()->pluck('year')->all());

        $student->update(['is_active' => false]);
        $this->assertSame('2027-04-01 00:00:00', $student->fresh()?->deactivated_at?->format('Y-m-d H:i:s'));
        $camera->updateCheckinState(null, paused: true);
        $this->assertSame('2027-04-01 00:00:00', $camera->fresh()?->paused_at?->format('Y-m-d H:i:s'));
    }

    // ホームの「今日の授業」も、同じ時計の今日（受付の画面と、日付が食い違わない）
    #[TestWith(['2026-12-16 08:35', 1])] // 水曜（授業がある日）
    #[TestWith(['2026-12-17 08:35', 0])] // 木曜
    public function test_dashboard_follows_the_injected_clock(string $at, int $lessons): void
    {
        $this->withoutVite();
        $year = AcademicYearFactory::new()->create(['year' => 2026]);
        $teacher = TeacherFactory::new()->create();
        $subject = SubjectFactory::new()->create(['academic_year_id' => $year->id]);
        $subject->schedules()->create(['day_of_week' => 3, 'period_start' => 1, 'period_end' => 1]);
        $subject->teachers()->attach($teacher->id);
        $this->actingAs($teacher, 'teacher');

        $this->useClock($at);
        $this->get(route('teacher.dashboard'))->assertOk()->assertViewHas('todayRows', fn (Collection $rows): bool => $rows->count() === $lessons);
    }

    // 判定に使う「いま」を、時計を通さずに取っているところがないか（キャッシュの期限だけは、実際の時刻で数えるのでそのまま）
    public function test_code_does_not_read_the_time_directly(): void
    {
        $allowed = ['Support/SystemClock.php', 'Services/Face/FaceQuality.php', 'Services/Face/FaceIndex.php', 'Services/Face/FaceLookalikes.php'];
        $found = [];
        foreach (File::allFiles(app_path()) as $file) {
            $code = (string) preg_replace('#^\s*(//|/?\*).*$|\s//.*$#m', '', $file->getContents());
            // Windows では区切りが \ になるので、/ にそろえてから比べる（$allowed は / で書いてある）
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if (! in_array($path, $allowed, true)
                && preg_match('/(?<![>:$\w])(?<!function )(?:now|today)\(\)|Carbon(?:Immutable)?::(?:now|today)\(/', $code) === 1) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found);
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
