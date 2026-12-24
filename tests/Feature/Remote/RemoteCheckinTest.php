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

    // 回数制限は「学籍番号＋接続元」と「接続元」：ほかの接続元から間違いを送り続けても、本人は締め出されない
    public function test_identify_limit_cannot_be_used_to_lock_out_a_student_from_another_ip(): void
    {
        config(['school.rate_limits.remote_identify' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->identifyFrom('198.51.100.9', ['keyword' => "x{$i}"])->assertOk();
        }
        $this->identifyFrom('198.51.100.9')->assertStatus(429); // 同じ接続元からは止める

        $this->identifyFrom('203.0.113.5')->assertOk()->assertJsonPath('result', 'ready'); // 本人は別の接続元から入れる
    }

    // 1台の端末（ブラウザ）が、授業全体の枠を使い切らないように、セッションごとにも数える
    public function test_identify_is_limited_per_session(): void
    {
        config(['school.rate_limits.remote_identify_session' => 2]);
        $browser = fn (string $id) => $this->withCredentials()->withCookie(config()->string('session.cookie'), str_repeat($id, 40));

        $browser('a');
        $this->identifyFrom('198.51.100.9', ['student_number' => '1000001'])->assertOk();
        $this->identifyFrom('198.51.100.9', ['student_number' => '1000002'])->assertOk();
        $this->identifyFrom('198.51.100.9', ['student_number' => '1000003'])->assertStatus(429);

        $browser('b'); // 同じ接続元の、ほかの生徒の端末は止まらない
        $this->identifyFrom('198.51.100.9')->assertOk()->assertJsonPath('result', 'ready');
    }

    // 同じ接続元（学校の IP）から、2つの授業が同時に出席URLを使っても、枠は出席URLごとに別々
    public function test_links_do_not_share_the_limit_of_the_school_address(): void
    {
        config(['school.rate_limits.remote_identify_link' => 1, 'school.rate_limits.remote_checkin_link' => 1]);
        $this->identifyFrom('198.51.100.9')->assertOk();
        $this->identifyFrom('198.51.100.9')->assertStatus(429);

        $other = $this->link->replicate();
        $other->subject_id = $this->wednesdaySubject($this->teacher)->id;
        $other->token = Str::random(strlen($this->link->token));
        $other->save();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->postJson(route('remote.identify', $other), ['student_number' => $this->student->student_number, 'keyword' => 'x'])
            ->assertOk();
    }

    // 出席URL＋接続元ごとの枠：学籍番号を替えながら送っても、同じ接続元からは止める
    public function test_identify_is_limited_per_link_and_ip_across_student_numbers(): void
    {
        config(['school.rate_limits.remote_identify_link' => 2]);

        $this->identifyFrom('198.51.100.9', ['student_number' => '1000001'])->assertOk();
        $this->identifyFrom('198.51.100.9', ['student_number' => '1000002'])->assertOk();
        $this->identifyFrom('198.51.100.9', ['student_number' => '1000003'])->assertStatus(429);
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
