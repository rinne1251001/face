<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Camera;
use App\Services\Checkin\SilentCameras;
use Carbon\CarbonImmutable;
use Database\Factories\ClassroomFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 通信が止まっている教室のカメラを、管理者の画面に出す（Camera::markSeen()・SilentCameras）
 *   2026-12-16（水）8:35。101教室では、水曜1限（受付 8:30〜9:50）がある。102教室には授業がない
 */
class SilentCamerasTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Camera $camera;

    private Camera $idle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->camera = $this->cameraIn('101教室');
        $this->idle = $this->cameraIn('102教室');
        $this->wednesdaySubject()->schedules()->sole()->rooms()->create(['classroom_id' => $this->camera->classroom_id]);
    }

    // 授業の一覧を聞きに来るたびに、日時と未送信の件数を残す。書くのは1分に1回まで（updated_at は変えない）
    public function test_polling_records_the_time_and_the_pending_count_once_a_minute(): void
    {
        $this->actingAs($this->camera, 'camera');
        $updatedAt = $this->camera->updated_at;

        foreach ([['08:35:00', '3', '08:35:00', 3], ['08:35:40', '2', '08:35:00', 3], ['08:36:00', '0', '08:36:00', 0], ['08:37:01', 'x', '08:37:01', null], ['08:38:02', '999999', '08:38:02', 65535]] as [$now, $pending, $seen, $count]) {
            $this->travelTo(CarbonImmutable::parse(self::TODAY.' '.$now));
            $this->getJson(route('camera.lessons', ['pending' => $pending]))->assertOk();
            $this->camera->refresh();
            $this->assertSame([$seen, $count], [$this->camera->last_seen_at?->format('H:i:s'), $this->camera->pending_count], $now);
        }
        $this->assertTrue($this->camera->updated_at->equalTo($updatedAt));
    }

    // 残せなくても、授業の一覧は返す
    public function test_a_failed_write_does_not_break_the_lessons(): void
    {
        $this->actingAs($this->camera, 'camera');
        DB::listen(static function ($query): void {
            if (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'last_seen_at')) {
                throw new RuntimeException('書けない');
            }
        });
        $this->getJson(route('camera.lessons', ['pending' => 1]))->assertOk()->assertJsonPath('open', true);
    }

    public function test_only_cameras_that_should_be_running_are_listed(): void
    {
        $this->assertSilent('08:29:00', []);                 // 受付開始の前
        $this->assertSilent('08:30:00', ['101教室']);         // 一度も通信がない。授業のない102教室は入れない
        $this->seen('08:31:00');
        $this->assertSilent('08:36:00', []);                 // ちょうど5分
        $this->assertSilent('08:36:01', ['101教室']);
        $this->assertSilent('09:51:00', []);                 // 最後の受付が終わった
        $this->camera->update(['can_login' => false]);
        $this->assertSilent('09:00:00', []);                 // 使っていないカメラ
    }

    // 未送信が残っていれば、授業がなくなったあと（放課後）でも、その日のうちは出す
    public function test_pending_checkins_are_listed_until_the_day_ends(): void
    {
        $this->seen('08:31:00', 4);
        $this->assertSilent('12:00:00', ['101教室']);
        $this->assertSilent('20:00:00', ['101教室']);
        $this->travelTo(CarbonImmutable::parse('2026-12-17 08:00'));
        $this->assertSame([], app(SilentCameras::class)->find());
    }

    public function test_admin_screens_show_the_notice_and_the_list(): void
    {
        $this->actingAsAdmin();
        $this->seen('08:31:00', 2);
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 08:40:00'));

        foreach (['admin.students.index', 'admin.cameras.index'] as $route) {
            $this->get(route($route))->assertOk()->assertSeeText('通信が止まっているカメラが1台あります。')->assertSeeText('101教室（08:31まで通信・未送信2件）');
        }
        $this->get(route('admin.cameras.index', ['sort' => 'last_seen']))->assertSeeInOrder(['102教室', '—', '101教室', '2026/12/16 08:31', '2件']);
        $this->get(route('admin.cameras.show', $this->camera))->assertOk()->assertSeeText('2026/12/16 08:31（未送信の受付 2件）');

        $this->camera->update(['can_login' => false]);
        $this->get(route('admin.students.index'))->assertOk()->assertDontSeeText('通信が止まっているカメラ');
    }

    public function test_teachers_do_not_see_the_notice(): void
    {
        $this->actingAsTeacher();
        $this->get(route('teacher.dashboard'))->assertOk()->assertDontSeeText('通信が止まっているカメラ');
    }

    private function cameraIn(string $room): Camera
    {
        return Camera::query()->create(['classroom_id' => ClassroomFactory::new()->create(['name' => $room])->id, 'login_id' => 'camera_'.substr($room, 0, 3), 'password' => 'password123', 'can_login' => true]);
    }

    private function seen(string $time, int $pending = 0): void
    {
        $this->camera->refresh()->markSeen(CarbonImmutable::parse(self::TODAY.' '.$time), $pending);
    }

    /** @param  list<string>  $rooms */
    private function assertSilent(string $time, array $rooms): void
    {
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' '.$time));
        $this->assertSame($rooms, array_map(static fn (Camera $camera): ?string => $camera->classroom?->name, app(SilentCameras::class)->find()), $time);
    }
}
