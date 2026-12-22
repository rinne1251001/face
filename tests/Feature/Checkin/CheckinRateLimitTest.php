<?php

declare(strict_types=1);

namespace Tests\Feature\Checkin;

use App\Models\Camera;
use App\Services\Checkin\CheckinTime;
use Database\Factories\ClassroomFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 受付の回数制限（AppServiceProvider::checkinLimits()。教室のカメラで確かめる。先生の受付も同じ数え方）
 *   ・端末にためておいた受付の送り直しかは、captured_at から届くまでの遅れで決める（QueuedCheckin）
 *     X-Checkin-Queued ヘッダーを付けても、送り直しの枠には入らない
 *   ・受付の場の枠・送り直しの枠とは別に、合計の枠でも数える
 */
class CheckinRateLimitTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        config([
            'school.rate_limits.camera_checkin' => 2,
            'school.rate_limits.camera_checkin_queued' => 2,
            'school.rate_limits.camera_checkin_total' => 3,
        ]);

        $room = ClassroomFactory::new()->create();
        $camera = Camera::query()->create(['classroom_id' => $room->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $this->actingAs($camera, 'camera');
    }

    // ヘッダーを付けても、受付の場の枠で数える（自己申告で枠は増えない）
    public function test_queued_header_does_not_open_another_bucket(): void
    {
        $this->touch(0)->assertOk();
        $this->touch(0)->assertOk();
        $this->touch(0)->assertTooManyRequests();
        $this->touch(0, ['X-Checkin-Queued' => '1'])->assertTooManyRequests();
    }

    // 30秒より遅れて届いた送信は送り直しの枠。ただし合計の枠（3回）を超えたら断る
    public function test_late_sends_use_queued_bucket_within_total(): void
    {
        $this->touch(0)->assertOk();
        $this->touch(0)->assertOk();
        $this->touch(0)->assertTooManyRequests();   // 受付の場の枠（2回）を使い切った

        $this->touch(60)->assertOk();               // 送り直しの枠（合計で3回目）
        $this->touch(300)->assertTooManyRequests(); // 送り直しの枠は残っているが、合計の枠（3回）を超える
    }

    // 判定に端末の時刻を使わない送信（日付が違う・古すぎる・先の時刻・形が違う）は、遅れていても受付の場の枠で数える
    public function test_times_not_used_for_judgement_count_as_inline(): void
    {
        $this->touch(0)->assertOk();
        $this->touch(0)->assertOk();

        $this->touch(24 * 3600)->assertTooManyRequests();     // 前の日
        $this->touch(7 * 3600)->assertTooManyRequests();      // max_delayed_seconds（6時間）より前
        $this->touch(-60)->assertTooManyRequests();           // 先の時刻
        $this->touch(null, [], '2026-12-16 08:00:00')->assertTooManyRequests(); // 形が違う
    }

    /** @param  array<string, string>  $headers */
    private function touch(?int $secondsAgo, array $headers = [], ?string $capturedAt = null): TestResponse
    {
        $capturedAt ??= now()->utc()->subSeconds($secondsAgo ?? 0)->format(CheckinTime::CLIENT_FORMAT);

        return $this->withHeaders($headers)->postJson(route('camera.checkin.card'), [
            'idm' => 'FFFFFFFFFFFFFFFF',
            'request_id' => (string) Str::uuid(),
            'captured_at' => $capturedAt,
        ]);
    }
}
