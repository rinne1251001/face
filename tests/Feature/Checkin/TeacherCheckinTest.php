<?php

declare(strict_types=1);

namespace Tests\Feature\Checkin;

use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\CardRead;
use App\Models\MatchLog;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinAudit;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Support\BuildsSchool;
use Tests\Support\FakeFaces;
use Tests\TestCase;

/**
 * 先生の受付の顔認証（POST teacher/subjects/{subject}/checkin）
 *   MatchFace … 同じ request_id の再送は、照合し直さずに最初の結果を返す。中身が違う・ほかの端末からなら 409
 *   RecordAttendance … 先生が消した記録は、端末の送り直しで戻らない（revised）
 *   CheckinAudit … 使い捨ての値で断った受付は、受付の監査ログに残る
 */
class TeacherCheckinTest extends TestCase
{
    use BuildsSchool;
    use FakeFaces;
    use RefreshDatabase;

    private Teacher $teacher;

    private Subject $subject;

    private Student $student;

    private TestHandler $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['school.checkin.challenge.enabled' => true]);
        $this->setUpSchool();

        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->student = $this->studentOf($this->subject);
        $this->registerFace($this->student);

        // 受付の監査ログを、ファイルではなくテスト用の入れ物に書く
        $this->audit = new TestHandler;
        $this->app->instance(CheckinAudit::class, new CheckinAudit(new Logger('checkin', [$this->audit])));

        $this->actingAsTeacher($this->teacher);
    }

    public function test_resend_with_same_request_id_returns_first_result_without_matching_again(): void
    {
        $payload = $this->payload();

        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'recorded');
        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'recorded'); // 再送も「記録しました」

        $this->assertSame(1, MatchLog::query()->count());   // 照合ログは増えない
        $this->assertSame(1, Attendance::query()->count()); // 出席の記録も1件
    }

    public function test_same_request_id_with_different_face_is_conflict(): void
    {
        $payload = $this->payload();
        $this->checkin($payload)->assertOk();

        // 古い request_id に、別の特徴量を付けて送り直す（照合・使い捨ての値を飛ばして出席にしようとする）
        $this->checkin(['embedding' => $this->capture($this->student)] + $payload)->assertStatus(409);

        $this->assertSame(1, MatchLog::query()->count());
    }

    public function test_same_request_id_from_another_teacher_is_conflict(): void
    {
        $payload = $this->payload();
        $this->checkin($payload)->assertOk();

        $other = TeacherFactory::new()->create();
        $this->subject->teachers()->attach($other->id);
        $this->actingAsTeacher($other);

        $this->checkin($payload)->assertStatus(409);
    }

    public function test_record_removed_by_teacher_is_not_restored_by_resend(): void
    {
        $payload = $this->payload();
        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'recorded');

        // 先生が誤認識に気づいて、表から「未記録」に戻す
        $this->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => self::TODAY,
            'before' => json_encode(["{$this->student->id}-1" => 'present']), // 画面に出ていた出欠
            'statuses' => [$this->student->id => [1 => 'none']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, Attendance::query()->count());
        $this->assertSame(1, AttendanceChange::query()->where('request_id', $payload['request_id'])->count());

        // 端末にたまっていた送り直しが、あとから届く
        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'revised');
        $this->assertSame(0, Attendance::query()->count());
    }

    public function test_challenge_failure_is_written_to_audit_log(): void
    {
        $payload = $this->payload();
        $payload['challenge_action'] = $payload['challenge_action'] === 'nod' ? 'turn_left' : 'nod'; // 求めた動作と違う

        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'challenge_failed');

        $this->assertSame(0, MatchLog::query()->count()); // 照合はしない（照合ログも書かない）
        $this->assertTrue($this->audit->hasWarningThatContains('checkin.challenge_failed'));
        $record = $this->audit->getRecords()[0];
        $this->assertSame('wrong_action', $record->context['reason']);
        $this->assertSame($this->teacher->id, $record->context['teacher_id']);
        $this->assertSame($payload['request_id'], $record->context['request_id']);
        $this->assertSame(8, strlen((string) $record->context['nonce_prefix'])); // 値の全体は残さない
    }

    public function test_unknown_nonce_is_rejected(): void
    {
        $payload = ['challenge_nonce' => str_repeat('a', 64)] + $this->payload();

        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'challenge_failed');
        $this->assertSame('unknown', $this->audit->getRecords()[0]->context['reason']);
    }

    // 入校証＋顔認証：顔認証で一緒に届く IDm も、card と同じ ResolveCardTouch::handle() で確かめる（カメラの受付と同じ文）
    //   タッチの記録は card のときの1行だけ（顔認証では増やさない）
    public function test_card_then_face_uses_same_card_check_as_card_touch(): void
    {
        $card = $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);

        $this->postJson(route('teacher.checkin.card', $this->subject), ['idm' => '0123456789ABCDEF', 'period' => 1, 'request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('result', 'ready');

        // かざしてから顔を写すまでの間に、入校証が停止された
        $card->update(['is_active' => false]);
        $this->checkin($this->payload() + ['idm' => '0123456789ABCDEF'])
            ->assertOk()
            ->assertJsonPath('result', 'card_inactive')
            ->assertJsonPath('message', '使用停止中の入校証です。');
        $this->checkin($this->payload() + ['idm' => 'FFFFFFFFFFFFFFFF'])
            ->assertOk()
            ->assertJsonPath('result', 'unknown_card')
            ->assertJsonPath('message', '登録されていない入校証です。管理者に登録を依頼してください。');

        $card->update(['is_active' => true]);
        $this->checkin($this->payload() + ['idm' => '0123456789ABCDEF'])
            ->assertOk()->assertJsonPath('result', 'recorded');

        $this->assertSame(1, CardRead::query()->count());
    }

    // 入校証のタッチの送り直し（同じ request_id・同じ入校証・同じ受付の方法）はタッチの記録を増やさない
    //   同じ request_id が、別の入校証や別の受付の方法（入校証のみ ↔ 入校証＋顔認証）で使われたら 409
    public function test_card_touch_request_id_is_bound_to_the_card_and_mode(): void
    {
        $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        $other = $this->studentOf($this->subject);
        $other->cards()->create(['idm' => 'FEDCBA9876543210', 'is_active' => true]);
        $touch = ['idm' => '0123456789ABCDEF', 'period' => 1, 'request_id' => (string) Str::uuid(), 'card_only' => true];

        $this->postJson(route('teacher.checkin.card', $this->subject), $touch)->assertOk()->assertJsonPath('result', 'recorded');
        $this->postJson(route('teacher.checkin.card', $this->subject), $touch)->assertOk()->assertJsonPath('result', 'recorded');
        $this->postJson(route('teacher.checkin.card', $this->subject), ['idm' => 'FEDCBA9876543210'] + $touch)->assertConflict();
        $this->postJson(route('teacher.checkin.card', $this->subject), ['card_only' => false] + $touch)->assertConflict();

        $this->assertSame(1, CardRead::query()->count());
        $this->assertSame(1, Attendance::query()->count());
    }

    /** @param  array<string, mixed>  $payload */
    private function checkin(array $payload): TestResponse
    {
        return $this->postJson(route('teacher.checkin.store', $this->subject), $payload);
    }

    // 受付の画面が送る値（使い捨ての値は、サーバーから1つもらう）
    /** @return array<string, mixed> */
    private function payload(): array
    {
        $challenge = $this->postJson(route('teacher.checkin.challenges', $this->subject), ['batch_id' => (string) Str::uuid()])->assertOk()->json('challenges.0');

        return [
            'model_version' => config('face.model_version'),
            'embedding' => $this->capture($this->student),
            'real' => 0.99,
            'live' => 0.99,
            'period' => 1,
            'request_id' => (string) Str::uuid(),
            'challenge_nonce' => $challenge['nonce'],
            'challenge_action' => $challenge['action'],
        ];
    }
}
