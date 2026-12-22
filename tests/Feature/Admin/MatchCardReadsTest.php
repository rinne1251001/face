<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Enums\TimeSource;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\CardRead;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Services\Checkin\OccurredAt;
use Carbon\CarbonImmutable;
use Database\Factories\ClassroomFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 照合ログの画面の「入校証」（入校証のタッチの記録 card_reads。Admin\MatchController）
 *   タッチと、そのタッチで記録した出席は、同じ request_id で結びつける（時刻の近さでは推測しない）
 */
class MatchCardReadsTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Subject $subject;

    private Student $student;

    private StudentCard $card;

    private Camera $camera;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();

        $this->subject = $this->wednesdaySubject();
        $this->student = $this->studentOf($this->subject);
        $this->card = $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        $this->camera = Camera::query()->create(['classroom_id' => ClassroomFactory::new()->create()->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
    }

    // 同じ生徒が続けて2回タッチした（2回目は記録済みで、出席を作っていない）：出席がつくのは、記録したタッチだけ
    public function test_attendance_is_attached_only_to_the_touch_that_recorded_it(): void
    {
        $recorded = $this->touch();
        $this->touch(); // 同じ秒の、記録しなかったタッチ
        $this->cardAttendance($recorded->request_id);

        $list = $this->list();

        $this->assertSame(2, substr_count($list, '<td>成功</td>'));
        $this->assertSame(1, substr_count($list, '記録あり'));
    }

    // 遅れて届いたタッチは、かざした時刻と、届いた時刻の両方を出す
    public function test_delayed_touch_shows_captured_and_received_times(): void
    {
        $occurred = new OccurredAt(CarbonImmutable::parse(self::TODAY.' 08:31:20'), TimeSource::ClientDelayed, CarbonImmutable::now());
        CardRead::recordTouch($this->card, $this->student->id, (string) Str::uuid(), ['camera_id' => $this->camera->id], $occurred, cardOnly: true);

        $list = $this->list();

        $this->assertStringContainsString('2026/12/16 08:31:20', $list);
        $this->assertStringContainsString('届いた時刻 2026/12/16 08:35:00', $list);
    }

    // 授業で絞り込むと、その授業の出席を記録したタッチだけを出す
    public function test_subject_filter_matches_touches_by_request_id(): void
    {
        $recorded = $this->touch();
        $this->touch();
        $this->cardAttendance($recorded->request_id);

        $list = $this->list(['subject_id' => $this->subject->id]);

        $this->assertSame(1, substr_count($list, '<td>成功</td>'));
        $this->assertSame(1, substr_count($list, '記録あり'));
    }

    private function touch(): CardRead
    {
        $occurred = new OccurredAt(CarbonImmutable::now(), TimeSource::Client, CarbonImmutable::now());

        return CardRead::recordTouch($this->card, $this->student->id, (string) Str::uuid(), ['camera_id' => $this->camera->id], $occurred, cardOnly: true);
    }

    private function cardAttendance(?string $requestId): void
    {
        Attendance::query()->create([
            'student_id' => $this->student->id,
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'status' => AttendanceStatus::Present,
            'method' => AttendanceMethod::Card,
            'request_id' => $requestId,
        ]);
    }

    // 一覧の表の部分（Ajax の返事）
    /** @param  array<string, int>  $filters */
    private function list(array $filters = []): string
    {
        return (string) $this->get(route('admin.matches.index', ['method' => 'card'] + $filters), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->getContent();
    }
}
