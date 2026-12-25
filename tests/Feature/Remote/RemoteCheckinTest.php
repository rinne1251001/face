<?php

declare(strict_types=1);

namespace Tests\Feature\Remote;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\CalendarDay;
use App\Models\CheckinChallenge;
use App\Models\MatchLog;
use App\Models\RemoteLink;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\AttendanceStats;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\RemoteTicket;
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
 *   照合ログには、送ってきた端末の IP アドレス・ブラウザ・端末の目印も残る。照合ログに残らない断りは、受付の監査ログに残る
 *   顔認証の前は、名前も出欠の種類も返さない。学籍番号が違う・受講者でないも、同じ返事にする
 *   同じ端末から何人も記録したら、その全員の出席に「要確認」を付ける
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

    private const INVALID = '学籍番号かキーワードが違うか、この授業の受講者ではありません。';

    private Teacher $teacher;

    private Subject $subject;

    private Student $student;

    private Student $classmate;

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
        // 受講生は、受付のたびに読み直さない（LessonRoster のキャッシュ）ので、受付の前に足しておく
        $this->classmate = $this->studentOf($this->subject);
        $this->registerFace($this->classmate);

        $this->link = RemoteLink::query()->create([
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'opens_at' => '09:00',
            'closes_at' => '09:10',
            'keyword' => 'Sakura',
            'teacher_id' => $this->teacher->id,
        ]);

        $this->withCredentials()->withUnencryptedCookies([RemoteTicket::COOKIE => $this->ticket()]); // 画面を開いてもらった整理券

        // 受付の監査ログを、ファイルではなくテスト用の入れ物に書く
        $this->audit = new TestHandler;
        $this->app->instance(CheckinAudit::class, new CheckinAudit(new Logger('checkin', [$this->audit])));
    }

    public function test_page_opens_by_token_and_is_not_indexed(): void
    {
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $this->link->token);

        $this->get($this->link->url())
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<title>国語の出席受付</title>', false)
            ->assertSeeText('12/16（水）1限　受付 9:00〜9:10');

        $this->get('/remote/'.Str::random(RemoteLink::TOKEN_LENGTH))->assertNotFound();
        $this->get('/remote/'.$this->link->id)->assertNotFound(); // 連番の id では開けない
    }

    // 生徒に配る URL は APP_URL から作る（先生がいま開いているホスト名は使わない）
    public function test_url_is_built_from_app_url_not_the_teachers_host(): void
    {
        config(['app.url' => 'https://school.example.jp/']);

        $this->assertSame('https://school.example.jp/remote/'.$this->link->token, $this->link->url());

        $this->actingAsTeacher($this->teacher);
        $this->withServerVariables(['HTTP_HOST' => '192.168.0.5'])
            ->get('http://192.168.0.5/teacher/remote-links')
            ->assertOk()
            ->assertSee('data-copy="https://school.example.jp/remote/'.$this->link->token.'"', false);
    }

    // キーワードが違う・学籍番号がない・停止中の生徒・受講者でない は、どれも同じ返事（どれかを教えない）。使い捨ての値も出さない
    public function test_invalid_keyword_number_and_non_taker_get_the_same_answer(): void
    {
        $outsider = $this->studentOf(); // 在籍しているが、国語の受講生ではない
        $graduate = $this->studentOf($this->subject);
        $graduate->update(['is_active' => false]);

        $answers = [
            $this->identify(['keyword' => 'Momiji'])->assertOk()->json(),
            $this->identify(['student_number' => '0000000'])->assertOk()->json(),
            $this->identify(['student_number' => $graduate->student_number])->assertOk()->json(),
            $this->identify(['student_number' => $outsider->student_number])->assertOk()->json(),
        ];
        foreach ($answers as $answer) {
            $this->assertSame(['result' => 'invalid', 'message' => self::INVALID], $answer);
        }
        $this->assertSame(0, CheckinChallenge::query()->count());

        // 受付の監査ログ：理由・出席URL・接続元・ブラウザ（間違った学籍番号やキーワードそのものは残さない）
        $records = $this->audit->getRecords();
        $this->assertSame('checkin.remote_rejected', $records[0]->message);
        $this->assertSame(['invalid', 'invalid', 'invalid', 'not_enrolled'], array_map(static fn ($r): mixed => $r->context['reason'], $records));
        $this->assertSame($outsider->id, $records[3]->context['student_id']);
        $this->assertSame($this->link->id, $records[0]->context['remote_link_id']);
        $this->assertSame('127.0.0.1', $records[0]->context['ip']);
        $this->assertSame(self::USER_AGENT, $records[0]->context['user_agent']);
        $this->assertStringNotContainsString('Momiji', json_encode($records, JSON_UNESCAPED_UNICODE) ?: '');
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
        $challenge = CheckinChallenge::query()->sole();
        $response->assertJsonPath('challenge_nonce', $challenge->nonce)->assertJsonPath('challenge_action', $challenge->action);
        $this->assertSame($this->link->id, $challenge->remote_link_id);
        $this->assertNull($challenge->teacher_id);
        $this->assertNull($challenge->camera_id);
    }

    // 顔写真が登録されていない生徒は、顔認証に進ませない（何度やっても一致しないため）
    public function test_student_without_face_photos_is_told_so(): void
    {
        $unregistered = $this->studentOf($this->subject); // 受付の前に足す（受講生のキャッシュは、最初の受付で作られる）

        $this->identify(['student_number' => $unregistered->student_number])->assertOk()
            ->assertJsonPath('result', 'no_face')
            ->assertJsonPath('message', '顔写真が登録されていないため、出席URLでは記録できません。先生に伝えてください。');
        $this->assertSame(0, CheckinChallenge::query()->count());
    }

    // 受付時間の外は、キーワードが合っているかを確かめる前に断る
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

    // 記録済みかどうかも、出欠の種類（公欠・欠席など）も、顔が一致してから返す
    public function test_already_recorded_is_told_only_after_the_face_matches(): void
    {
        Attendance::query()->create([
            'student_id' => $this->student->id,
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'status' => AttendanceStatus::Excused,
            'method' => AttendanceMethod::Manual,
        ]);

        // 顔認証の前：記録がない生徒とまったく同じ形の返事
        $recorded = $this->identify()->assertOk()->assertJsonPath('result', 'ready')->json();
        $notRecorded = $this->identify(['student_number' => $this->classmate->student_number])->assertOk()->json();
        $this->assertSame(['result', 'message', 'challenge_nonce', 'challenge_action'], array_keys($recorded));
        $this->assertSame([array_keys($notRecorded), $notRecorded['message']], [array_keys($recorded), $recorded['message']]);

        // ほかの人の顔では、記録済みかもわからない
        $this->identify()->assertOk();
        $this->checkin($this->payload($this->classmate))->assertOk()->assertJsonPath('result', 'mismatch')->assertJsonMissingPath('status_label');

        // 本人の顔なら、記録済みと、その出欠を返す（記録は変えない）
        $this->identify()->assertOk();
        $this->checkin($this->payload($this->student))->assertOk()->assertJsonPath('result', 'already')->assertJsonPath('status_label', '公欠');
        $this->assertSame(AttendanceMethod::Manual, $this->attendanceOf($this->student)->method);
    }

    // 顔が一致したら、方法 URL・出席で記録する（9:05 は教室のカメラなら遅刻だが、出席URLの受付時間の中なので出席）
    //   名前と出欠の種類は、ここで返す。照合ログに、出席URL・IP アドレス・ブラウザ・端末の目印が残る
    public function test_matching_face_records_present_by_url_with_client_info(): void
    {
        $this->identify()->assertOk();
        $deviceId = (string) Str::uuid();
        $this->checkin($this->payload($this->student, $deviceId))->assertOk()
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
        // 端末ID そのものは残さず、出席URLごとの HMAC だけを残す
        $this->assertSame(64, strlen((string) $log->device_hash));
        $this->assertStringNotContainsString($deviceId, (string) $log->device_hash);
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

    // 授業の期間（前期など）が終わったあとの補講：曜日と時限が時間割どおりなら、生徒も出席を取れる。受講者でない生徒・休学中の生徒は取れない
    public function test_lesson_outside_the_term_can_be_recorded(): void
    {
        $this->subject->update(['start_date' => '2026-04-01', 'end_date' => '2026-09-30']);
        $outsider = $this->studentOf();
        $away = $this->studentOf($this->subject);
        $this->registerFace($away);
        StudentLeave::query()->create(['student_id' => $away->id, 'type' => 'leave', 'start_date' => '2026-12-01', 'end_date' => null]);

        $this->identify(['student_number' => $outsider->student_number])->assertOk()->assertJsonPath('result', 'invalid');
        $this->identify(['student_number' => $away->student_number])->assertOk()->assertJsonPath('result', 'invalid');
        $this->identify()->assertOk()->assertJsonPath('result', 'ready');
        $this->checkin($this->payload($this->student))->assertOk()->assertJsonPath('result', 'recorded');

        // 出席一覧に出て、受付が終わったら、記録がない受講生（$classmate）は欠席に数える
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 12:00:00'));
        $this->actingAsTeacher($this->teacher);
        $this->get(route('teacher.subjects.attendance', [$this->subject, 'date' => self::TODAY]))->assertOk()->assertSeeText([$this->student->name, $this->classmate->name]);
        $records = app(AttendanceStats::class)->forSubject($this->subject->refresh());
        $this->assertSame([1, 1], [$records->where('student_id', $this->student->id)->sum('present'), $records->where('student_id', $this->classmate->id)->sum('absent')]);
        $this->assertSame(2, $records->count());
    }

    // 授業の期間の外でも、休校の日は受け付けない（発行したあとで休校になった日も）
    public function test_lesson_outside_the_term_is_closed_on_a_school_holiday(): void
    {
        $this->subject->update(['start_date' => '2026-04-01', 'end_date' => '2026-09-30']);
        CalendarDay::query()->create(['date' => self::TODAY, 'timetable_date' => null]);

        $this->identify()->assertOk()->assertJsonPath('result', 'closed');
    }

    // 記録できたあとの送り直しが、受付時間を過ぎて届いても「記録しました」（最初の送信が届いた時刻で判定する）
    public function test_resend_after_the_window_closed_is_still_recorded(): void
    {
        $this->identify()->assertOk();
        $payload = $this->payload($this->student);
        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'recorded');

        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 09:12:00')); // 受付は 9:10 まで
        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'recorded')->assertJsonPath('status_label', '出席');
        $this->assertSame(1, Attendance::query()->count());
        $this->assertSame(1, MatchLog::query()->count());

        // 送り直しでない（新しい request_id）なら、受付時間の外として断る
        $this->checkin(['request_id' => (string) Str::uuid()] + $payload)->assertOk()->assertJsonPath('result', 'closed');
    }

    // ほかの生徒の顔では記録しない（名前も返さない）。断った照合も、IP アドレス付きで照合ログに残る
    public function test_other_students_face_is_mismatch_without_name(): void
    {
        $this->identify()->assertOk();
        $response = $this->checkin($this->payload($this->classmate))->assertOk()
            ->assertJsonPath('result', 'mismatch')
            ->assertJsonMissingPath('student');

        $this->assertStringNotContainsString($this->student->name, (string) $response->getContent());
        $this->assertSame(0, Attendance::query()->count());
        $log = MatchLog::query()->sole();
        $this->assertFalse($log->accepted);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertSame('mismatch', collect($this->audit->getRecords())->last()?->context['reason']);
    }

    // 同じ端末から2人が記録したら、2人とも「要確認」（生徒への返事には出さない）。別の端末なら付けない
    public function test_two_students_from_the_same_device_are_flagged_for_review(): void
    {
        $phone = (string) Str::uuid();
        $third = $this->studentOf($this->subject); // 受付の前に足す（受講生のキャッシュは、最初の受付で作られる）
        $this->registerFace($third);

        $this->identify()->assertOk();
        $this->checkin($this->payload($this->student, $phone))->assertOk()->assertJsonPath('result', 'recorded');
        $this->assertFalse($this->attendanceOf($this->student)->needs_review); // 1人目だけなら付けない

        // 同じスマホで、クラスメートの分も記録する
        $this->identify(['student_number' => $this->classmate->student_number])->assertOk();
        $response = $this->checkin($this->payload($this->classmate, $phone))->assertOk()
            ->assertJsonPath('result', 'recorded')
            ->assertJsonPath('needs_review', false);
        $this->assertStringNotContainsString('確認', (string) $response->json('message'));
        $this->assertTrue($this->attendanceOf($this->student)->needs_review);
        $this->assertTrue($this->attendanceOf($this->classmate)->needs_review);
        $this->assertStringContainsString('同じ端末', $this->attendanceOf($this->classmate)->reviewNote());

        // 別の端末から記録した生徒には付けない
        $this->identify(['student_number' => $third->student_number])->assertOk();
        $this->checkin($this->payload($third, (string) Str::uuid()))->assertOk()->assertJsonPath('result', 'recorded');
        $this->assertFalse($this->attendanceOf($third)->needs_review);

        // 先生の編集画面には、同じ端末の印が出る
        $this->actingAsTeacher($this->teacher);
        $this->get(route('teacher.remote-links.edit', $this->link))->assertOk()->assertSeeText('同じ端末 A');
    }

    // 受け付けている間に、先生が出席URLを別のコマに変えた：受け付けたコマの出席として残し、出席URLからは外す
    public function test_record_is_detached_when_the_link_moved_to_another_lesson_meanwhile(): void
    {
        $moved = false;
        Attendance::creating(function () use (&$moved): void {
            if (! $moved) {
                $moved = true;
                RemoteLink::query()->whereKey($this->link->id)->update(['period' => 2]);
            }
        });

        $this->identify()->assertOk();
        $this->checkin($this->payload($this->student))->assertOk()->assertJsonPath('result', 'recorded');

        $this->assertTrue($moved);
        $attendance = $this->attendanceOf($this->student);
        $this->assertSame([1, AttendanceMethod::Url, null], [$attendance->period, $attendance->method, $attendance->remote_link_id]);
        $this->assertSame($this->link->id, MatchLog::query()->sole()->remote_link_id); // どの出席URLで照合したかは残る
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
        $this->identify()->assertOk();
        $payload = $this->payload($this->student);
        $this->checkin($payload)->assertOk()->assertJsonPath('result', 'recorded');

        $this->actingAsTeacher($this->teacher);
        $this->postJson(route('teacher.checkin.store', $this->subject), ['period' => 1] + $payload)->assertStatus(409);

        // まだ使っていない、出席URLの値（記録済みの生徒には発行しないので、ほかの受講生で受け取る）
        $this->identify(['student_number' => $this->classmate->student_number])->assertOk()->assertJsonPath('result', 'ready');
        $unused = CheckinChallenge::query()->whereNull('request_id')->sole();
        $this->postJson(route('teacher.checkin.store', $this->subject), [
            'period' => 1,
            'request_id' => (string) Str::uuid(),
            'challenge_nonce' => $unused->nonce,
            'challenge_action' => $unused->action,
        ] + $payload)->assertOk()->assertJsonPath('result', 'challenge_failed');
    }

    // 画面を開くと整理券をもらう。もう持っていれば、同じものを使い続ける（枠を増やせないように）。期限の半分を過ぎたら、新しくする
    //   開くだけなら、セッションも作らない
    public function test_page_gives_a_ticket_without_starting_a_session(): void
    {
        $open = fn (?string $ticket) => $this->withUnencryptedCookies([RemoteTicket::COOKIE => $ticket ?? ''])->get($this->link->url())->assertOk();

        $cookie = $open(null)->assertCookieMissing(config()->string('session.cookie'))->assertCookieMissing('XSRF-TOKEN')->getCookie(RemoteTicket::COOKIE, false);
        $this->assertNotNull($cookie);
        $this->assertSame(['/remote', true, 'lax'], [$cookie->getPath(), $cookie->isHttpOnly(), $cookie->getSameSite()]);
        $this->assertMatchesRegularExpression('/^n\.[0-9]{10}\.[0-9a-f]{32}\.[A-Za-z0-9_-]{22}$/', (string) $cookie->getValue());

        $open($cookie->getValue())->assertCookieMissing(RemoteTicket::COOKIE);
        $this->travel(13)->hours();
        $this->assertNotSame($cookie->getValue(), $open($cookie->getValue())->getCookie(RemoteTicket::COOKIE, false)?->getValue());
    }

    // 署名は、nginx の secure_link_md5 "種類.期限.乱数 秘密の値" で確かめられる形（docs/operations.md の設定と同じ）
    public function test_ticket_signature_matches_the_nginx_settings(): void
    {
        config(['school.remote_ticket.secret' => 'abc123']);
        [$kind, $expires, $random, $signature] = explode('.', (string) app(RemoteTicket::class)->issue(false)->getValue());

        $this->assertSame(strtr(base64_encode(md5("{$kind}.{$expires}.{$random} abc123", true)), ['+' => '-', '/' => '_', '=' => '']), $signature);
    }

    // 整理券がない・書き換えた・期限切れ・ほかのサイトからの送信は断る（セッションも作らない）
    public function test_requests_without_a_valid_ticket_are_refused(): void
    {
        $valid = $this->ticket();
        $known = 'k'.substr($valid, 1); // 種類だけを書き換えた
        foreach ([null, '', 'x', $known, substr($valid, 0, -1).(str_ends_with($valid, 'A') ? 'B' : 'A')] as $value) {
            $this->withUnencryptedCookies([RemoteTicket::COOKIE => $value ?? '']);
            $this->identify()->assertForbidden()->assertJsonPath('result', 'ticket')->assertCookieMissing(config()->string('session.cookie'));
            $this->checkin([])->assertForbidden();
        }
        $this->withUnencryptedCookies([RemoteTicket::COOKIE => $valid]);
        $this->withHeader('Sec-Fetch-Site', 'cross-site');
        $this->identify()->assertForbidden();
        $this->withHeader('Sec-Fetch-Site', 'same-origin');
        $this->identify()->assertOk()->assertJsonPath('result', 'ready');
        $this->travel(25)->hours();
        $this->identify()->assertForbidden();
    }

    // 回数は、整理券（ブラウザ）ごとに数える。同じ接続元から、ほかの整理券で送り続けられても・同じ学籍番号で間違い続けられても、本人は止まらない
    public function test_limits_are_counted_per_ticket_not_per_address_or_number(): void
    {
        config(['school.rate_limits.remote_identify' => 2, 'school.rate_limits.remote_checkin' => 1]);
        $use = fn (string $ticket) => $this->withUnencryptedCookies([RemoteTicket::COOKIE => $ticket]);

        for ($i = 0; $i < 5; $i++) {
            $use($this->ticket());
            $this->identify(['keyword' => 'x'])->assertOk();
            $this->identify(['keyword' => 'x'])->assertOk();
            $this->identify(['keyword' => 'x'])->assertStatus(429);
        }
        $use($this->ticket());
        $this->identify()->assertOk()->assertJsonPath('result', 'ready');
        $this->checkin($this->payload($this->student))->assertOk()->assertJsonPath('result', 'recorded');
        $this->checkin([])->assertStatus(429);
    }

    // 出席できたブラウザには、別の種類の整理券を配る（nginx が、接続元の合計では数えない）
    public function test_recorded_browsers_get_a_known_ticket(): void
    {
        $this->identify()->assertOk()->assertCookieMissing(RemoteTicket::COOKIE);
        $cookie = $this->checkin($this->payload($this->student))->assertJsonPath('result', 'recorded')->getCookie(RemoteTicket::COOKIE, false);
        $this->assertStringStartsWith('k.', (string) $cookie?->getValue());

        // 画面を開き直しても、そのまま。期限の半分を過ぎたら、同じ種類の新しい整理券
        $this->withUnencryptedCookies([RemoteTicket::COOKIE => (string) $cookie?->getValue()])->get($this->link->url())->assertCookieMissing(RemoteTicket::COOKIE);
        $this->travel(100)->days();
        $this->assertStringStartsWith('k.', (string) $this->get($this->link->url())->getCookie(RemoteTicket::COOKIE, false)?->getValue());
    }

    // キーワードの間違いが続いている接続元：止めずに、はじめてのブラウザの記録に「要確認」を付ける。ほかの接続元・出席できたことがあるブラウザには付けない
    public function test_many_wrong_keywords_flag_first_time_browsers_of_that_address(): void
    {
        config(['school.remote_wrong_keywords.max' => 3]);
        $third = $this->studentOf($this->subject);
        $this->registerFace($third);
        for ($i = 0; $i < 3; $i++) {
            $this->identify(['keyword' => "x{$i}"])->assertOk();
        }

        foreach ([[$this->student, false, '127.0.0.1', true], [$this->classmate, true, '127.0.0.1', false], [$third, false, '203.0.113.5', false]] as [$student, $known, $ip, $flagged]) {
            $this->withUnencryptedCookies([RemoteTicket::COOKIE => $this->ticket($known)]);
            $this->identifyFrom($ip, ['student_number' => $student->student_number])->assertJsonPath('result', 'ready');
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson(route('remote.checkin', ['remoteLink' => $this->link->token]), $this->payload($student))
                ->assertJsonPath('result', 'recorded')->assertJsonPath('needs_review', false);
            $this->assertSame($flagged, $this->attendanceOf($student)->needs_review);
        }
        $this->assertStringContainsString('キーワードの間違い', $this->attendanceOf($this->student)->reviewNote());
    }

    // プロキシの後ろ：信頼するプロキシ（config/trustedproxy.php）から届いたときだけ、X-Forwarded-For の接続元を使う
    public function test_client_ip_comes_from_trusted_proxy_header_only(): void
    {
        config(['trustedproxy.proxies' => ['10.0.0.10']]);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.10'])
            ->withHeader('X-Forwarded-For', '203.0.113.7')
            ->postJson(route('remote.identify', ['remoteLink' => $this->link->token]), ['student_number' => '0000000', 'keyword' => 'x'])
            ->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->withHeader('X-Forwarded-For', '203.0.113.8')
            ->postJson(route('remote.identify', ['remoteLink' => $this->link->token]), ['student_number' => '0000000', 'keyword' => 'x'])
            ->assertOk();

        $ips = array_map(static fn ($r): mixed => $r->context['ip'], $this->audit->getRecords());
        $this->assertSame(['203.0.113.7', '198.51.100.9'], $ips); // 信頼しない接続元の X-Forwarded-For は使わない
    }

    private function ticket(bool $known = false): string
    {
        return (string) app(RemoteTicket::class)->issue($known)->getValue();
    }

    /** @param  array<string, string>  $values */
    private function identify(array $values = []): TestResponse
    {
        return $this->identifyFrom('127.0.0.1', $values);
    }

    /** @param  array<string, string>  $values */
    private function identifyFrom(string $ip, array $values = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeader('User-Agent', self::USER_AGENT)
            ->postJson(route('remote.identify', ['remoteLink' => $this->link->token]), $values + [
                'student_number' => $this->student->student_number,
                'keyword' => 'Sakura',
            ]);
    }

    /** @param  array<string, mixed>  $payload */
    private function checkin(array $payload): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('User-Agent', self::USER_AGENT)
            ->postJson(route('remote.checkin', ['remoteLink' => $this->link->token]), $payload);
    }

    private function attendanceOf(Student $student): Attendance
    {
        return Attendance::query()->where('student_id', $student->id)->sole();
    }

    // 画面が送る値（使い捨ての値は、identify でもらった最新のもの）
    /** @return array<string, mixed> */
    private function payload(Student $face, ?string $deviceId = null, bool $withChallenge = true): array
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
            'device_id' => $deviceId ?? (string) Str::uuid(),
        ];
    }
}
