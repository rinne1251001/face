<?php

declare(strict_types=1);

namespace Tests\Feature\Checkin;

use App\Models\CheckinChallenge;
use App\Models\Subject;
use App\Services\Checkin\CheckinAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 使い捨ての値の補充（ChallengeIssuer::issue()）
 *   ・返事が端末に届かずに送り直されたら（同じ batch_id）、前と同じ値を返す（だれも持っていない値が枠を占めない）
 *   ・上限に届いて発行できなければ、理由を返事と受付の監査ログに出す
 */
class ChallengeBatchTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private TestHandler $audit;

    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->subject = $this->wednesdaySubject($this->actingAsTeacher());

        $this->audit = new TestHandler;
        $this->app->instance(CheckinAudit::class, new CheckinAudit(new Logger('checkin', [$this->audit])));
    }

    // 返事が10回続けて失われても、同じ batch_id なら値は増えず、上限に届かない
    public function test_resent_refill_returns_the_same_challenges(): void
    {
        $batchId = (string) Str::uuid();
        $first = $this->refill($batchId)->assertOk()->json('challenges');
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame($first, $this->refill($batchId)->assertOk()->json('challenges'));
        }

        $this->assertCount(config()->integer('school.checkin.challenge.batch'), $first);
        $this->assertSame(count($first), CheckinChallenge::query()->count());

        // 次の補充（別の batch_id）は、新しい値
        $next = $this->refill((string) Str::uuid())->assertOk()->json('challenges');
        $this->assertSame([], array_intersect(array_column($first, 'nonce'), array_column($next, 'nonce')));
    }

    public function test_limit_is_reported_in_the_response_and_audit_log(): void
    {
        config(['school.checkin.challenge.batch' => 20, 'school.checkin.challenge.max_unused' => 40]);
        $this->refill((string) Str::uuid())->assertJsonCount(20, 'challenges')->assertJsonPath('reason', null);
        $this->refill((string) Str::uuid())->assertJsonCount(20, 'challenges');
        $this->assertFalse($this->audit->hasWarningRecords());

        $this->refill((string) Str::uuid())
            ->assertOk()
            ->assertJsonPath('challenges', [])
            ->assertJsonPath('reason', 'too_many_unused')
            ->assertJsonPath('message', '確認用の値を発行できる数の上限に届いています。ログインし直すと、また発行できます。');

        $this->assertTrue($this->audit->hasWarningThatContains('checkin.challenge_limit_reached'));
        $this->assertSame(40, $this->audit->getRecords()[0]->context['unused']);
    }

    public function test_batch_id_is_required(): void
    {
        $this->postJson(route('teacher.checkin.challenges', $this->subject))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['batch_id' => '画面が古いため受け付けできません。ページを再読み込みしてください。']);
    }

    private function refill(string $batchId): TestResponse
    {
        return $this->postJson(route('teacher.checkin.challenges', $this->subject), ['batch_id' => $batchId]);
    }
}
