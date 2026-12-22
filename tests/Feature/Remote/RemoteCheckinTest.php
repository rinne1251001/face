<?php

declare(strict_types=1);

namespace Tests\Feature\Remote;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\CheckinChallenge;
use App\Models\MatchLog;
use App\Models\RemoteLink;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinAudit;
use Carbon\CarbonImmutable;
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
 * 出席URL（/remote/{token}。RemoteCheckinController）
 *   学籍番号とキーワード（identify）→ 顔認証（checkin）。顔は、学籍番号の生徒の顔とだけ比べる
 *   記録の方法は URL。受付時間は出席URLごとに先生が決めた時間で、その中は出席（教室のカメラの受付時間とは別）
 *   照合ログには、送ってきた端末の IP アドレスとブラウザも残る。照合ログに残らない断りは、受付の監査ログに残る
 *
 * 2026-12-16（水）9:05。国語は水曜1限（教室のカメラの受付時間なら、9:01 からは遅刻）
 *   出席URL：1限・受付 9:00〜9:10・キーワード「Sakura」
 */
class RemoteCheckinTest extends TestCase
{
    use BuildsSchool;
    use FakeFaces;
    use RefreshDatabase;

    private const USER_AGENT = 'Mozilla/5.0 (TestPhone) RemoteCheckinTest/1.0';

    private Teacher $teacher;

    private Subject $subject;

    private Student $student;

    private RemoteLink $link;

    private TestHandler $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['school.checkin.challenge.enabled' => true]);
        $this->setUpSchool('09:05:00');

        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->subject->update(['name' => '国語']);
        $this->student = $this->studentOf($this->subject);
        $this->registerFace($this->student);

        $this->link = RemoteLink::query()->create([
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'opens_at' => '09:00',
            'closes_at' => '09:10',
            'keyword' => 'Sakura',
            'teacher_id' => $this->teacher->id,
        ]);

        // 受付の監査ログを、ファイルではなくテスト用の入れ物に書く
        $this->audit = new TestHandler;
        $this->app->instance(CheckinAudit::class, new CheckinAudit(new Logger('checkin', [$this->audit])));
    }

    public function test_page_opens_by_token_and_is_not_indexed(): void
    {
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $this->link->token);
        $this->assertStringEndsWith('/remote/'.$this->link->token, $this->link->url());

        $this->get($this->link->url())
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<title>国語の出席受付</title>', false)
            ->assertSeeText('12/16（水）1限　受付 9:00〜9:10');

        $this->get('/remote/'.Str::random(RemoteLink::TOKEN_LENGTH))->assertNotFound();
        $this->get('/remote/'.$this->link->id)->assertNotFound(); // 連番の id では開けない
    }

    // 学籍番号とキーワードのどちらが違っても、同じ返事（どちらが合っていたかを教えない）。使い捨ての値も出さない
    public function test_wrong_keyword_and_unknown_student_number_get_the_same_answer(): void
    {
        $wrongKeyword = $this->identify(['keyword' => 'Momiji'])->assertOk()->json();
        $unknownNumber = $this->identify(['student_number' => '0000000'])->assertOk()->json();

        $this->assertSame(['result' => 'invalid', 'message' => '学籍番号かキーワードが違います。'], $wrongKeyword);
        $this->assertSame($wrongKeyword, $unknownNumber);
        $this->assertSame(0, CheckinChallenge::query()->count());

        // 受付の監査ログ：理由・出席URL・接続元・ブラウザ（間違った学籍番号やキーワードそのものは残さない）
        $record = $this->audit->getRecords()[0];
        $this->assertSame('checkin.remote_rejected', $record->message);
        $this->assertSame('invalid', $record->context['reason']);
        $this->assertSame($this->link->id, $record->context['remote_link_id']);
        $this->assertNull($record->context['student_id']);
        $this->assertSame('127.0.0.1', $record->context['ip']);
        $this->assertSame(self::USER_AGENT, $record->context['user_agent']);
        $this->assertStringNotContainsString('Momiji', json_encode($this->audit->getRecords(), JSON_UNESCAPED_UNICODE) ?: '');
    }

    // キーワードは、全角・半角と大文字・小文字を区別しない（学籍番号も全角で入れてよい）
    public function test_keyword_and_student_number_ignore_width_and_case(): void
    {
        $this->identify([
            'student_number' => mb_convert_kana($this->student->student_number, 'N'),
            'keyword' => ' ｓａｋｕｒａ ',
        ])->assertOk()->assertJsonPath('result', 'ready');
    }

    // 学籍番号とキーワードが合っても、名前は返さない（名前を返すのは、顔が一致してから）
    public function test_ready_issues_one_challenge_without_revealing_the_name(): void
    {
        $response = $this->identify()->assertOk()
            ->assertJsonPath('result', 'ready')
            ->assertJsonMissingPath('student');

        $this->assertStringNotContainsString($this->student->name, (string) $response->getContent());
        $this->assertSame(64, strlen((string) $response->json('challenge.nonce')));
        $challenge = CheckinChallenge::query()->sole();
        $this->assertSame($this->link->id, $challenge->remote_link_id);
        $this->assertNull($challenge->teacher_id);
        $this->assertNull($challenge->camera_id);
    }

    // 受付時間の外は、学籍番号・キーワードが合っているかを確かめる前に断る
    public function test_identify_outside_the_link_window_is_closed(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 09:11:00'));
        $this->identify(['keyword' => 'wrong'])->assertOk()
            ->assertJsonPath('result', 'closed')
            ->assertJsonPath('message', '受付は終わりました（12/16（水）1限 9:00〜9:10）。出席は先生に伝えてください。');

        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 08:59:00'));
        $this->identify()->assertOk()
            ->assertJsonPath('result', 'closed')
            ->assertJsonPath('message', '受付は 12/16（水）1限 9:00〜9:10 からです。');
    }

    public function test_student_who_does_not_take_the_lesson_is_rejected(): void
    {
        $other = $this->studentOf(); // 在籍しているが、国語の受講生ではない

        $this->identify(['student_number' => $other->student_number])->assertOk()
            ->assertJsonPath('result', 'not_enrolled')
            ->assertJsonMissingPath('student');
        $this->assertSame('not_enrolled', $this->audit->getRecords()[0]->context['reason']);
        $this->assertSame($other->id, $this->audit->getRecords()[0]->context['student_id']);
    }

    public function test_already_recorded_lesson_skips_face_check(): void
    {
        Attendance::query()->create([
            'student_id' => $this->student->id,
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'status' => AttendanceStatus::Late,
            'method' => AttendanceMethod::Face,
        ]);

        $this->identify()->assertOk()
            ->assertJsonPath('result', 'already')
            ->assertJsonPath('message', 'この授業はもう記録されています（遅刻）。');
        $this->assertSame(0, CheckinChallenge::query()->count());
    }

    // 顔が一致したら、方法 URL・出席で記録する（9:05 は教室のカメラなら遅刻だが、出席URLの受付時間の中なので出席）
    //   照合ログに、出席URL・IP アドレス・ブラウザが残る
    public function test_matching_face_records_present_by_url_with_client_info(): void
    {
        $this->identify()->assertOk();
        $this->checkin($this->payload($this->student))->assertOk()
            ->assertJsonPath('result', 'recorded')
            ->assertJsonPath('student.name', $this->student->name)
            ->assertJsonPath('status_label', '出席');

        $attendance = Attendance::query()->sole();
        $this->assertSame(AttendanceMethod::Url, $attendance->method);
        $this->assertSame(AttendanceStatus::Present, $attendance->status);
        $this->assertSame($this->link->id, $attendance->remote_link_id);
        $this->assertNull($attendance->camera_id);
        $this->assertNull($attendance->recorded_by_teacher_id);
        $this->assertFalse($attendance->needs_review);
        $this->assertSame('URL', $attendance->methodLabel());

        $log = MatchLog::query()->sole();
        $this->assertSame($attendance->match_log_id, $log->id);
        $this->assertSame($this->link->id, $log->remote_link_id);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertSame(self::USER_AGENT, $log->user_agent);
        $this->assertSame('出席URL', $log->sourceLabel());
    }

    // 受付時間は、教室のカメラの受付時間（1限は 8:30〜9:50）とは別に決められる
    public function test_link_window_is_independent_of_the_camera_window(): void
    {
        $this->link->update(['opens_at' => '10:00', 'closes_at' => '10:05']);
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 10:03:00'));

        $this->identify()->assertOk()->assertJsonPath('result', 'ready');
        $this->checkin($this->payload($this->student))->assertOk()->assertJsonPath('result', 'recorded');
        $this->assertSame(AttendanceStatus::Present, Attendance::query()->sole()->status);
    }

    // ほかの生徒の顔では記録しない（名前も返さない）。断った照合も、IP アドレス付きで照合ログに残る
    public function test_other_students_face_is_mismatch_without_name(): void
    {
        $other = $this->studentOf($this->subject);
        $this->registerFace($other);

        $this->identify()->assertOk();
        $response = $this->checkin($this->payload($other))->assertOk()
            ->assertJsonPath('result', 'mismatch')
            ->assertJsonMissingPath('student');

        $this->assertStringNotContainsString($this->student->name, (string) $response->getContent());
        $this->assertSame(0, Attendance::query()->count());
        $log = MatchLog::query()->sole();
        $this->assertFalse($log->accepted);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertSame('mismatch', collect($this->audit->getRecords())->last()?->context['reason']);
    }

    // 学籍番号とキーワードを送らずに、顔認証だけを送っても記録しない
    public function test_checkin_without_identify_must_restart(): void
    {
        $this->checkin($this->payload($this->student, withChallenge: false))->assertOk()->assertJsonPath('result', 'restart');
        $this->assertSame(0, MatchLog::query()->count());
    }

    // 出席URLで使った request_id・発行した使い捨ての値は、先生の受付では使えない（MatchLog::isFrom()・ChallengeIssuer::consume()）
    public function test_request_id_and_challenge_of_a_link_cannot_be_used_by_a_teacher(): void
    {
        // 受講生は、受付のたびに読み直さない（LessonRoster のキャッシュ）ので、受付の前に足しておく
        $other = $this->studentOf($this->subject);

        $this->identify()->assertOk();
        $payload = $this->payload($this->student);
        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'recorded');

        $this->actingAsTeacher($this->teacher);
        $this->postJson(route('teacher.checkin.store', $this->subject), ['period' => 1] + $payload)->assertStatus(409);

        // まだ使っていない、出席URLの値（記録済みの生徒には発行しないので、ほかの受講生で受け取る）
        $this->identify(['student_number' => $other->student_number])->assertOk()->assertJsonPath('result', 'ready');
        $unused = CheckinChallenge::query()->whereNull('request_id')->sole();
        $this->postJson(route('teacher.checkin.store', $this->subject), [
            'period' => 1,
            'request_id' => (string) Str::uuid(),
            'challenge_nonce' => $unused->nonce,
            'challenge_action' => $unused->action,
        ] + $payload)->assertOk()->assertJsonPath('result', 'challenge_failed');
    }

    // 学籍番号ごとの回数制限（キーワードを総当たりで試されないように）
    public function test_identify_is_rate_limited_per_student_number(): void
    {
        config(['school.rate_limits.remote_identify' => 2]);

        $this->identify(['keyword' => 'a'])->assertOk();
        $this->identify(['keyword' => 'b'])->assertOk();
        $this->identify()->assertStatus(429);
    }

    /** @param  array<string, string>  $values */
    private function identify(array $values = []): TestResponse
    {
        return $this->withHeader('User-Agent', self::USER_AGENT)->postJson(route('remote.identify', ['remoteLink' => $this->link->token]), $values + [
            'student_number' => $this->student->student_number,
            'keyword' => 'Sakura',
        ]);
    }

    /** @param  array<string, mixed>  $payload */
    private function checkin(array $payload): TestResponse
    {
        return $this->withHeader('User-Agent', self::USER_AGENT)->postJson(route('remote.checkin', ['remoteLink' => $this->link->token]), $payload);
    }

    // 画面が送る値（使い捨ての値は、identify でもらった最新のもの）
    /** @return array<string, mixed> */
    private function payload(Student $face, bool $withChallenge = true): array
    {
        $challenge = $withChallenge ? CheckinChallenge::query()->whereNull('request_id')->latest('id')->firstOrFail() : null;

        return [
            'model_version' => config('face.model_version'),
            'embedding' => $this->capture($face),
            'real' => 0.99,
            'live' => 0.99,
            'request_id' => (string) Str::uuid(),
            'challenge_nonce' => $challenge?->nonce,
            'challenge_action' => $challenge?->action,
        ];
    }
}