<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Jobs\RebuildFaceIndex;
use App\Services\ClassHours;
use App\Services\Face\FaceIndexVersion;
use App\Services\Face\FaceLookalikes;
use App\Services\SchoolPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * 照合の索引・顔が似ている生徒どうしの紐づけを、授業の時間帯（登校の受付と重なる時間）に作り直さない
 *   ClassHours … 1限の受付開始（9:00 − 30分）から retention.prune.run_after（16:40）と最後の時限の終わりの遅いほうまで
 *   FaceIndexVersion::bump() … after_response なら、授業の時間帯は返事のあとでも作り直さない
 *   FaceLookalikes::refreshAfterCheckin() … 受付の通信のあとからは、授業の時間帯は計算しない（queue ならジョブを入れる）
 */
class FaceRebuildTimingTest extends TestCase
{
    use RefreshDatabase;

    private const DURING_CLASSES = '2026-12-16 08:35:00';

    private const AFTER_CLASSES = '2026-12-16 17:00:00';

    public function test_class_hours_span_from_first_checkin_to_run_after(): void
    {
        $hours = new ClassHours(new SchoolPeriods([1 => ['start' => '09:00', 'end' => '09:50'], 7 => ['start' => '15:40', 'end' => '16:30']], 30), '16:40');

        $this->assertFalse($hours->contains(CarbonImmutable::parse('2026-12-16 08:29')));
        $this->assertTrue($hours->contains(CarbonImmutable::parse('2026-12-16 08:30')));
        $this->assertTrue($hours->contains(CarbonImmutable::parse('2026-12-16 16:39')));
        $this->assertFalse($hours->contains(CarbonImmutable::parse('2026-12-16 16:40')));

        // 最後の時限の終わりが run_after より遅ければ、その終わりの分まで
        $late = new ClassHours(new SchoolPeriods([1 => ['start' => '09:00', 'end' => '17:00']], 30), '16:40');
        $this->assertTrue($late->contains(CarbonImmutable::parse('2026-12-16 17:00')));
        $this->assertFalse($late->contains(CarbonImmutable::parse('2026-12-16 17:01')));
    }

    public function test_bump_does_not_rebuild_after_response_during_classes(): void
    {
        config(['face.index.rebuild' => 'after_response']);
        Bus::fake();

        $this->travelTo(CarbonImmutable::parse(self::DURING_CLASSES, config('app.timezone')));
        app(FaceIndexVersion::class)->bump();
        Bus::assertNotDispatchedAfterResponse(RebuildFaceIndex::class);

        $this->travelTo(CarbonImmutable::parse(self::AFTER_CLASSES, config('app.timezone')));
        app(FaceIndexVersion::class)->bump();
        Bus::assertDispatchedAfterResponse(RebuildFaceIndex::class);
    }

    public function test_refresh_after_checkin_waits_until_classes_are_over(): void
    {
        config(['face.index.rebuild' => 'after_response']);
        $lookalikes = app(FaceLookalikes::class);
        $lookalikes->rebuildAll(); // 前回の控えがある状態（変わった生徒の分だけ計算できる）

        $this->travelTo(CarbonImmutable::parse(self::DURING_CLASSES, config('app.timezone')));
        Bus::fake();
        app(FaceIndexVersion::class)->bump();
        $this->assertFalse(app(FaceLookalikes::class)->refreshAfterCheckin(CarbonImmutable::now()));
        Bus::assertNothingDispatched();

        $this->travelTo(CarbonImmutable::parse(self::AFTER_CLASSES, config('app.timezone')));
        $this->assertTrue(app(FaceLookalikes::class)->refreshAfterCheckin(CarbonImmutable::now()));
        $this->assertFalse(app(FaceLookalikes::class)->refreshAfterCheckin(CarbonImmutable::now())); // 計算済み
    }

    // ジョブの時間の上限は、キューの retry_after より短い（計算している間に、同じジョブがもう1つ動き出さない）
    public function test_job_times_out_before_the_queue_retries_it(): void
    {
        $job = new RebuildFaceIndex;

        foreach (['database', 'redis', 'beanstalkd'] as $connection) {
            $this->assertLessThan(config()->integer("queue.connections.{$connection}.retry_after"), $job->timeout);
        }
        $this->assertTrue($job->failOnTimeout);
    }

    // キューのワーカーがあれば、授業の時間帯でもワーカーに作り直させる（受付のワーカーでは計算しない）
    public function test_refresh_after_checkin_queues_rebuild_during_classes_when_queue_is_used(): void
    {
        app(FaceLookalikes::class)->rebuildAll();

        $this->travelTo(CarbonImmutable::parse(self::DURING_CLASSES, config('app.timezone')));
        Bus::fake();
        config(['face.index.rebuild' => 'lazy']);
        app(FaceIndexVersion::class)->bump(); // 版だけ上げる（保存のあとのジョブは入れない）
        Bus::assertNothingDispatched();

        config(['face.index.rebuild' => 'queue']);
        $this->assertFalse(app(FaceLookalikes::class)->refreshAfterCheckin(CarbonImmutable::now()));
        Bus::assertDispatchedTimes(RebuildFaceIndex::class, 1); // 受付の通信のあとからは、計算せずにジョブを入れる
    }
}
