<?php

declare(strict_types=1);

namespace Tests\Feature\Checkin;

use App\Enums\AttendanceStatus;
use App\Enums\CheckinMode;
use App\Enums\TimeSource;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Camera;
use App\Models\CardRead;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinTime;
use Carbon\CarbonImmutable;
use Database\Factories\ClassroomFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 回線が切れていて、あとから届いた打刻（教室のカメラの、入校証のみの受付で確かめる。CheckinTime・OccurredAt）
 *   ・届くのが遅すぎた打刻は、届いた時刻の時限に記録しない（期限切れとして断り、受付の監査ログに残す）
 *   ・断った受付は、request_id・結果・かざした時刻を受付の監査ログに残す（CheckinAudit::refused()）
 */
class LateCheckinTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private const IDM = '0123456789ABCDEF';

    private TestHandler $audit;

    private Camera $camera;

    private Subject $first;

    private Subject $sixth;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('08:45:00');

        $this->audit = new TestHandler;
        $this->app->instance(CheckinAudit::class, new CheckinAudit(new Logger('checkin', [$this->audit])));

        // 同じ教室で、1限と6限に別の授業がある。生徒は両方を受ける
        $room = ClassroomFactory::new()->create();
        $this->camera = Camera::query()->create(['classroom_id' => $room->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $this->camera->updateCheckinState(CheckinMode::Card);
        $this->first = $this->wednesdaySubject();
        $this->sixth = $this->wednesdaySubject(null, 6, 6);
        $this->student = $this->studentOf($this->first);
        $this->sixth->students()->attach($this->student->id);
        foreach ([$this->first, $this->sixth] as $subject) {
            $subject->schedules()->sole()->rooms()->create(['classroom_id' => $room->id]);
        }
        $this->student->cards()->create(['idm' => self::IDM, 'is_active' => true]);

        $this->actingAs($this->camera, 'camera');
    }

    // 8:45 にかざした打刻が 14:46 に届いた（6時間を超えた）：6限の遅刻にしないで、期限切れとして断る
    public function test_too_old_touch_is_not_recorded_as_the_current_period(): void
    {
        $this->at('14:46:00');
        $requestId = (string) Str::uuid();

        $this->touch('08:45:00', '14:46:00', $requestId)->assertOk()->assertJsonPath('result', 'expired');

        $this->assertSame(0, Attendance::query()->count());
        $this->assertSame(0, CardRead::query()->count());
        $record = $this->audit->getRecords()[0];
        $this->assertSame('checkin.refused', $record->message);
        $this->assertSame('expired', $record->context['result']);
        $this->assertSame($requestId, $record->context['request_id']);
        $this->assertSame($this->camera->id, $record->context['camera_id']);
        $this->assertSame('2026-12-16T08:45:00+09:00', $record->context['captured_at']);
        $this->assertSame('2026-12-16T14:46:00+09:00', $record->context['received_at']);
    }

    // 6時間以内でも、かざした時刻の時限に記録する（届いた時刻に受付中の時限には記録しない）
    public function test_delayed_touch_is_recorded_in_the_period_it_was_captured(): void
    {
        $this->at('14:20:00'); // 6限の受付中（14:10〜）
        $this->touch('08:45:00', '14:20:00')->assertOk()->assertJsonPath('result', 'recorded');

        $attendance = Attendance::query()->sole();
        $this->assertSame($this->first->id, $attendance->subject_id);
        $this->assertSame(AttendanceStatus::Present, $attendance->status);
        $this->assertSame(TimeSource::ClientDelayed, $attendance->time_source);
        $this->assertTrue($attendance->needs_review);

        // タッチの記録にも、かざした時刻が残る（created_at は届いた時刻）
        $read = CardRead::query()->sole();
        $this->assertSame('08:45', $read->captured_at?->format('H:i'));
        $this->assertSame(TimeSource::ClientDelayed, $read->time_source);
    }

    // かざした時刻が受付時間の外（1限の受付が終わった 10:30）なら、届いた時刻の6限には替えずに断る
    public function test_delayed_touch_outside_any_window_is_not_moved_to_the_current_period(): void
    {
        $this->at('14:20:00');
        $this->touch('10:30:00', '14:20:00')->assertOk()->assertJsonPath('result', 'closed');

        $this->assertSame(0, Attendance::query()->count());
        $this->assertSame('closed', $this->audit->getRecords()[0]->context['result']);
    }

    // 端末の時計が1時間遅れていても、その場でかざしたのなら、届いた時刻で記録する（sent_at との差で見分ける）
    public function test_wrong_clock_is_not_mistaken_for_a_delay(): void
    {
        $this->touch('07:45:00', '07:45:01')->assertOk()->assertJsonPath('result', 'recorded');

        $attendance = Attendance::query()->sole();
        $this->assertSame(TimeSource::Server, $attendance->time_source);
        $this->assertSame('08:44', $attendance->checked_at?->format('H:i')); // 届いた 8:45:00 から、送るまでの1秒を戻した 8:44:59
        $this->assertFalse($attendance->needs_review);
    }

    // 端末の時計が3時間進んでいて、25分たまっていた受付：届いた時刻から25分戻した時刻で判定する
    public function test_queued_touch_from_a_wrong_clock_is_placed_by_its_age(): void
    {
        $this->at('09:10:00');
        $this->touch('11:45:00', '12:10:00')->assertOk()->assertJsonPath('result', 'recorded');

        $attendance = Attendance::query()->sole();
        $this->assertSame('08:45', $attendance->checked_at?->format('H:i'));
        $this->assertSame(AttendanceStatus::Present, $attendance->status);
        $this->assertTrue($attendance->needs_review);
    }

    // 8:55 にかざした打刻が端末にたまり、9:05 にかざし直した分が先に届いた：遅刻のまま「要確認」を付けて、食い違いを残す
    public function test_earlier_touch_arriving_after_a_later_one_is_flagged_for_review(): void
    {
        $this->at('09:05:00');
        $this->touch('09:05:00', '09:05:00')->assertOk()->assertJsonPath('result', 'recorded');
        $this->at('09:20:00');
        $requestId = (string) Str::uuid();
        $this->touch('08:55:00', '09:20:00', $requestId)->assertOk()->assertJsonPath('result', 'already');

        $attendance = Attendance::query()->sole();
        $this->assertSame([AttendanceStatus::Late, '09:05', true], [$attendance->status, $attendance->checked_at?->format('H:i'), $attendance->needs_review]);
        $this->assertSame('この記録（09:05:00）より先の打刻が、あとから届きました（かざした・写した時刻 08:55:00）。出欠が合っているか確かめてください。', $attendance->reviewNote());
        $conflict = AttendanceChange::query()->sole();
        $this->assertSame(['conflict', 'late', 'present', 'card', $requestId], [$conflict->action, $conflict->before_status, $conflict->after_status, $conflict->before_method, $conflict->request_id]);

        // 先生が確認済みにしたあとで、同じ打刻が送り直されても、印は戻らない
        $attendance->update(['needs_review' => false]);
        $this->touch('08:55:00', '09:20:00', $requestId)->assertOk()->assertJsonPath('result', 'already');
        $this->assertFalse(Attendance::query()->sole()->needs_review);
        $this->assertSame(1, AttendanceChange::query()->count());
    }

    // 1分ほどの遅れでも、出席・遅刻の境目をまたいで順番が入れ替わったら「要確認」にする。あとでかざした打刻・同じ出欠の打刻では、付けない
    public function test_only_an_earlier_touch_with_another_status_is_flagged(): void
    {
        $this->at('09:01:10');
        $this->touch('09:01:10', '09:01:10')->assertJsonPath('result', 'recorded'); // 遅刻
        $this->touch('09:01:00', '09:01:10')->assertJsonPath('result', 'already');  // 先の打刻だが、同じ遅刻
        $this->at('09:01:30');
        $this->touch('09:01:30', '09:01:30')->assertJsonPath('result', 'already');  // あとの打刻
        $this->assertFalse(Attendance::query()->sole()->needs_review);

        $this->at('09:01:40');
        $this->touch('09:00:30', '09:01:40')->assertJsonPath('result', 'already');  // 9:00 の打刻（出席）が、70秒遅れて届いた
        $this->assertTrue(Attendance::query()->sole()->needs_review);
        $this->assertSame(1, AttendanceChange::query()->count());
    }

    // 受講者でない・一時停止中で断ったときも、受付の監査ログに残る（名前と IDm は残さない）
    public function test_refused_touches_are_written_to_the_audit_log(): void
    {
        $other = $this->studentOf();
        $other->cards()->create(['idm' => 'FEDCBA9876543210', 'is_active' => true]);
        $requestId = (string) Str::uuid();
        $this->touch('08:45:00', '08:45:00', $requestId, 'FEDCBA9876543210')->assertOk()->assertJsonPath('result', 'not_enrolled');

        $this->camera->updateCheckinState(null, paused: true);
        $this->touch('08:45:00', '08:45:00')->assertOk()->assertJsonPath('result', 'paused');

        [$notEnrolled, $paused] = $this->audit->getRecords();
        $this->assertSame(['not_enrolled', $requestId, $other->id], [$notEnrolled->context['result'], $notEnrolled->context['request_id'], $notEnrolled->context['student_id']]);
        $this->assertSame('paused', $paused->context['result']);
        $log = json_encode([$notEnrolled->context, $paused->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('FEDCBA9876543210', $log);
        $this->assertStringNotContainsString($other->name, $log);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' '.$time, config('app.timezone')));
    }

    // $capturedAt・$sentAt … 端末の時計での時刻（学校の時刻で書く）
    private function touch(string $capturedAt, string $sentAt, ?string $requestId = null, string $idm = self::IDM): TestResponse
    {
        $client = fn (string $time): string => CarbonImmutable::parse(self::TODAY.' '.$time, config('app.timezone'))->utc()->format(CheckinTime::CLIENT_FORMAT);

        return $this->postJson(route('camera.checkin.card'), [
            'idm' => $idm,
            'request_id' => $requestId ?? (string) Str::uuid(),
            'captured_at' => $client($capturedAt),
            'sent_at' => $client($sentAt),
        ]);
    }
}
