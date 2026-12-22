<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Models\Camera;
use App\Models\RemoteLink;
use App\Services\Face\LivenessCheck;
use Database\Factories\ClassroomFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * なりすまし対策のしきい値（config/face.php の min_real・min_live）は、config だけに書く
 *   サーバーの判定（LivenessCheck）と、顔認証をするすべての画面（face-engine.js が partials.face-config から読む）で、同じ値になる
 */
class LivenessSettingsTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    public function test_server_and_every_face_screen_use_the_configured_thresholds(): void
    {
        config(['face.min_real' => 0.55, 'face.min_live' => 0.65]);
        $this->withoutVite();
        $this->setUpSchool();

        $check = app(LivenessCheck::class);
        $this->assertSame([true, false, false], [$check->passes(0.55, 0.65), $check->passes(0.54, 0.65), $check->passes(0.55, 0.64)]);

        $teacher = $this->actingAsTeacher();
        $subject = $this->wednesdaySubject($teacher);
        $this->actingAsAdmin();
        $this->actingAs(Camera::query()->create(['classroom_id' => ClassroomFactory::new()->create()->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]), 'camera');
        $link = RemoteLink::query()->create(['subject_id' => $subject->id, 'date' => self::TODAY, 'period' => 1, 'opens_at' => '08:30', 'closes_at' => '09:50', 'keyword' => 'Sakura', 'teacher_id' => $teacher->id]);

        $urls = [
            route('admin.faces.create', $this->studentOf()), route('admin.face.match.show'),
            route('teacher.checkin.show', $subject), route('camera.match'), route('remote.show', ['remoteLink' => $link->token]),
        ];
        foreach ($urls as $url) {
            $this->get($url)->assertOk()->assertSee('<div id="face-config" hidden data-min-real="0.55" data-min-live="0.65"></div>', false);
        }

        // face-engine.js を使う画面を増やしたら、ここにも足す
        $scripts = collect(File::files(resource_path('js')))->filter(fn ($file): bool => str_contains($file->getContents(), "from './face-engine.js'"));
        $this->assertCount(4, $scripts); // face-register・face-match・face-checkin（先生・カメラ）・remote-checkin
        $this->assertStringNotContainsString('minReal:', File::get(resource_path('js/face-quality.js')));
    }
}
