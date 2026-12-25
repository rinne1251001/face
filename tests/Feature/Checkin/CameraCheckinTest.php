<?php

declare(strict_types=1);

namespace Tests\Feature\Checkin;

use App\Actions\Roster\OpenedSubjects;
use App\Actions\Roster\SyncStudentSubjects;
use App\Enums\CheckinMode;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\CardRead;
use App\Models\CheckinEmbedding;
use App\Models\ClassLessonChange;
use App\Models\MatchLog;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\ClassroomAttendees;
use App\Services\Checkin\ClassroomLessonCache;
use App\Services\Face\EmbeddingShape;
use App\Services\Face\FaceVector;
use App\Services\Face\ReplayGuard;
use App\Services\LessonPlaces;
use Carbon\CarbonImmutable;
use Database\Factories\ClassroomFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\StudentFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\BuildsSchool;
use Tests\Support\FakeFaces;
use Tests\TestCase;

/**
 * 教室のカメラの受付（Camera\MatchController）
 *   入力のチェックは CameraCardRequest（card）・CameraCheckinRequest（store）。エラーの文は ReadsCheckinMeta と共通
 *   この教室で受ける生徒は ClassroomAttendees（受講の判定は LessonRoster）
 */
class CameraCheckinTest extends TestCase
{
    use BuildsSchool;
    use FakeFaces;
    use RefreshDatabase;

    private Camera $camera;

    private Subject $subject;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['school.checkin.challenge.enabled' => false]); // ここでは使い捨ての値は確かめない（TeacherCheckinTest で確かめる）
        $this->setUpSchool();

        $room = ClassroomFactory::new()->create();
        $this->camera = Camera::query()->create(['classroom_id' => $room->id, 'login_id' => 'camera_test', 'password' => 'password123', 'can_login' => true]);
        $this->subject = $this->wednesdaySubject();
        $this->subject->schedules()->sole()->rooms()->create(['classroom_id' => $room->id]); // 水曜 1限はこの教室
        $this->student = $this->studentOf($this->subject);
        $this->registerFace($this->student);

        $this->actingAs($this->camera, 'camera');
    }

    public function test_camera_screen_and_lessons_open(): void
    {
        $this->get(route('camera.match'))->assertOk();
        $this->getJson(route('camera.lessons'))->assertOk()->assertJsonPath('open', true);
    }

    public function test_card_request_uses_shared_messages(): void
    {
        $this->postJson(route('camera.checkin.card'), ['idm' => 'xyz'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'idm' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
                'request_id' => '画面が古いため受け付けできません。ページを再読み込みしてください。', // ReadsCheckinMeta の文（先生の受付と同じ）
            ]);
    }

    public function test_card_of_enrolled_student_goes_to_face_and_others_are_not_enrolled(): void
    {
        $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        $outsider = StudentFactory::new()->create();
        $outsider->cards()->create(['idm' => 'FEDCBA9876543210', 'is_active' => true]);

        $this->postJson(route('camera.checkin.card'), ['idm' => '0123456789abcdef', 'request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('result', 'ready');
        $this->postJson(route('camera.checkin.card'), ['idm' => 'FEDCBA9876543210', 'request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('result', 'not_enrolled');
    }

    public function test_face_only_checkin_records_attendance(): void
    {
        $this->camera->updateCheckinState(CheckinMode::Face);

        $this->postJson(route('camera.checkin.store'), [
            'model_version' => config('face.model_version'),
            'embedding' => $this->capture($this->student),
            'real' => 0.99,
            'live' => 0.99,
            'request_id' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('result', 'recorded');

        $this->assertSame(1, Attendance::query()->where('student_id', $this->student->id)->where('camera_id', $this->camera->id)->count());
    }

    // 照合ログと、使い回しの検知に使う特徴量は、両方残るか、どちらも残らないか（片方だけ残ると、その特徴量の使い回しを見つけられない）
    public function test_match_log_is_not_kept_without_the_embedding_for_replay_detection(): void
    {
        $this->camera->updateCheckinState(CheckinMode::Face);
        $payload = $this->facePayload();
        CheckinEmbedding::creating(static fn () => throw new RuntimeException('保存できない'));

        $this->postJson(route('camera.checkin.store'), $payload)->assertServerError();
        $this->assertSame(0, MatchLog::query()->count());

        // 送り直し（同じ request_id）で、どちらも残る
        CheckinEmbedding::flushEventListeners();
        $this->postJson(route('camera.checkin.store'), $payload)->assertOk()->assertJsonPath('result', 'recorded');
        $log = MatchLog::query()->sole();
        $this->assertSame($log->id, CheckinEmbedding::query()->sole()->match_log_id);
        $this->assertNotNull($log->captured_at);
    }

    // 教室ごとの授業は、全校の分を1回で作る。生徒のクラスや受講を変えたら、すぐに作り直す（1日のあいだ取っておくため）
    public function test_room_lessons_are_built_once_for_all_rooms_and_follow_roster_changes(): void
    {
        $cache = app(ClassroomLessonCache::class);
        $today = CarbonImmutable::parse(self::TODAY);
        $built = 0;
        DB::listen(function ($query) use (&$built): void {
            $built += (int) preg_match('/from .subject_schedules..*ends_on. = /', $query->sql);
        });

        $this->assertCount(1, $cache->forClassroom($this->camera->classroom_id, $today));
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame([], $cache->forClassroom(ClassroomFactory::new()->createQuietly()->id, $today));
        }
        $this->assertSame(1, $built);

        // クラスができて、受講生がそのクラスになった：クラスのホームルームの教室でも受ける
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'classroom_id' => $this->camera->classroom_id]);
        $before = $cache->forClassroom($this->camera->classroom_id, $today)[0]['room_class_ids'];
        $this->student->enrollments()->sole()->update(['school_class_id' => $class->id]);
        $this->assertSame([[null], [$class->id]], [$before, $cache->forClassroom($this->camera->classroom_id, $today)[0]['room_class_ids']]);
    }

    // 生徒ごとに教室を選んだ受講生は、その教室のカメラだけで受け付ける（生徒のカレンダーに出る教室と同じ）
    //   選んだ教室は、どのクラスも使っていない教室。クラスのほかの生徒は、これまでどおりクラスの教室
    public function test_student_with_own_room_attends_only_in_that_room(): void
    {
        $own = ClassroomFactory::new()->create();
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $schedule = $this->subject->schedules()->sole();
        $schedule->rooms()->update(['school_class_id' => $class->id]);
        $schedule->rooms()->create(['classroom_id' => $own->id]);
        $moved = $this->studentOf($this->subject, $class->id);
        $classmate = $this->studentOf($this->subject, $class->id);
        app(SyncStudentSubjects::class)->handle($moved, $this->year, [$this->subject->id], [$this->subject->id => [self::WEDNESDAY => $own->id]], new OpenedSubjects([$this->subject->id]));
        $this->assertSame(1, DB::table('subject_student_rooms')->count());

        $today = CarbonImmutable::parse(self::TODAY.' 08:35', config('app.timezone'));
        $attends = fn (int $roomId): array => array_values(array_intersect(
            [$moved->id, $classmate->id],
            app(ClassroomAttendees::class)->at($roomId, $today)->studentIds(),
        ));
        $this->assertSame([$classmate->id], $attends($this->camera->classroom_id));
        $this->assertSame([$moved->id], $attends($own->id));

        // 生徒のカレンダーに出る教室も同じ
        $place = app(LessonPlaces::class)->forStudent($moved, $class->id);
        $this->assertSame($own->name, $place(Subject::with('schedules.rooms')->findOrFail($this->subject->id), Carbon::parse(self::TODAY), 1));

        // 教室を選ばないように戻すと、すぐにクラスの教室に戻る
        app(SyncStudentSubjects::class)->handle($moved, $this->year, [$this->subject->id], [], new OpenedSubjects([$this->subject->id], [$this->subject->id => [self::WEDNESDAY => $own->id]]));
        $this->assertSame([[$moved->id, $classmate->id], []], [$attends($this->camera->classroom_id), $attends($own->id)]);
    }

    // 選んだ教室にいる生徒のクラスが、授業変更でこの時限を受けないときは、その教室に授業を出さない
    public function test_own_room_is_closed_when_the_class_does_not_take_the_period(): void
    {
        $own = ClassroomFactory::new()->create();
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $moved = $this->studentOf($this->subject, $class->id);
        DB::table('subject_student_rooms')->insert(['subject_id' => $this->subject->id, 'student_id' => $moved->id, 'day_of_week' => self::WEDNESDAY, 'classroom_id' => $own->id]);
        $this->studentOf($this->subject, SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id])->id);
        $cache = app(ClassroomLessonCache::class);
        $today = CarbonImmutable::parse(self::TODAY);
        $this->assertCount(1, $cache->forClassroom($own->id, $today));

        ClassLessonChange::query()->create([
            'group_id' => (string) Str::uuid(), 'type' => 'change', 'school_class_id' => $class->id, 'date' => self::TODAY,
            'period_start' => 1, 'period_end' => 1, 'from_subject_id' => $this->subject->id, 'to_subject_id' => $this->wednesdaySubject()->id,
        ]);
        $this->assertSame([], $cache->forClassroom($own->id, $today));
    }

    // 同じ特徴量が、別の request_id で同時に届いた：どちらも使い回しの確認を通ってから書こうとしても、記録できるのは1つだけ
    public function test_same_embedding_with_another_request_id_is_a_replay_even_when_concurrent(): void
    {
        $this->camera->updateCheckinState(CheckinMode::Face);
        $first = $this->facePayload();
        $second = ['request_id' => (string) Str::uuid()] + $first;

        // 2つ目の「使い回しの確認」が終わった直後（照合ログと特徴量を書く前）に、1つ目が先に確定したことにする
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $first): void {
            if (! $done && preg_match('/^select .id., .embedding. from .checkin_embeddings./', $query->sql) === 1) {
                $done = true;
                $unit = FaceVector::normalize($first['embedding'], app(EmbeddingShape::class), 'embedding');
                app(ReplayGuard::class)->remember($this->student->id, $unit, $first['request_id'], null);
            }
        });

        $this->postJson(route('camera.checkin.store'), $second)->assertOk()->assertJsonPath('result', 'replay');
        $this->assertTrue($done);
        $log = MatchLog::query()->sole();
        $this->assertSame([$second['request_id'], true, false], [$log->request_id, $log->replay, $log->accepted]);
        $this->assertSame(1, CheckinEmbedding::query()->count());
        $this->assertSame(0, Attendance::query()->count());
    }

    // 入校証＋顔認証：顔認証（store）で一緒に届く IDm も、card と同じ ResolveCardTouch::handle() で確かめる
    //   タッチの記録は card のときの1行だけ（store では増やさない）
    public function test_card_then_face_records_attendance_with_one_touch(): void
    {
        $this->camera->updateCheckinState(CheckinMode::CardFace);
        $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);

        $this->postJson(route('camera.checkin.card'), ['idm' => '0123456789ABCDEF', 'request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('result', 'ready');
        $this->postJson(route('camera.checkin.store'), $this->facePayload() + ['idm' => '0123456789abcdef'])
            ->assertOk()->assertJsonPath('result', 'recorded');

        $this->assertSame(1, CardRead::query()->count());
        $this->assertSame(1, Attendance::query()->where('student_id', $this->student->id)->count());
    }

    // かざしてから顔を写すまでの間に、入校証・生徒が停止されたとき：card と同じ文で断る（タッチの記録も増やさない）
    public function test_face_with_unusable_card_is_rejected_with_card_messages(): void
    {
        $this->camera->updateCheckinState(CheckinMode::CardFace);
        $card = $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => false]);

        $this->postJson(route('camera.checkin.store'), $this->facePayload() + ['idm' => '0123456789ABCDEF'])
            ->assertOk()
            ->assertJsonPath('result', 'card_inactive')
            ->assertJsonPath('message', '使用停止中の入校証です。');

        $card->update(['is_active' => true]);
        $this->student->update(['is_active' => false]);
        $this->postJson(route('camera.checkin.store'), $this->facePayload() + ['idm' => '0123456789ABCDEF'])
            ->assertOk()
            ->assertJsonPath('result', 'card_inactive')
            ->assertJsonPath('message', 'この入校証の生徒は停止中のため、受け付けできません。') // 名前は返さない
            ->assertJsonMissingPath('student');

        $this->postJson(route('camera.checkin.store'), $this->facePayload() + ['idm' => 'FFFFFFFFFFFFFFFF'])
            ->assertOk()
            ->assertJsonPath('result', 'unknown_card')
            ->assertJsonPath('message', '登録されていない入校証です。管理者に登録を依頼してください。');

        $this->assertSame(0, CardRead::query()->count());
        $this->assertSame(0, Attendance::query()->count());
    }

    // 一時停止中でも、端末にためておいた受付（その時刻で判定する、30秒より遅れて届いたもの）は断らない
    //   先の時刻は、届いた時刻で判定するので、ためておいた受付とはみなさず、一時停止中なら断る
    //   前の日・6時間より前の時刻は、一時停止に関係なく「期限切れ」で断る
    public function test_paused_camera_lets_through_only_queued_sends_judged_by_device_time(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 08:45:00', config('app.timezone'))); // 10分前も、受付時間（8:30〜）の中
        $this->camera->updateCheckinState(CheckinMode::CardFace, paused: true);
        $touch = fn (int $secondsAgo) => $this->postJson(route('camera.checkin.card'), [
            'idm' => 'FFFFFFFFFFFFFFFF',
            'request_id' => (string) Str::uuid(),
            'captured_at' => now()->utc()->subSeconds($secondsAgo)->format(CheckinTime::CLIENT_FORMAT),
        ])->assertOk();

        $touch(0)->assertJsonPath('result', 'paused');                // 受付の場の送信
        $touch(60)->assertJsonPath('result', 'unknown_card');         // ためておいた受付（端末の時刻で判定）
        $touch(10 * 60)->assertJsonPath('result', 'unknown_card');    // ためておいた受付（要確認になる遅れ）
        $touch(24 * 3600)->assertJsonPath('result', 'expired');       // 前の日の時刻
        $touch(7 * 3600)->assertJsonPath('result', 'expired');        // max_delayed_seconds（6時間）より前
        $touch(-60)->assertJsonPath('result', 'paused');              // 先の時刻
    }

    // 返事だけが回線で失われた、入校証のみの受付の送り直し（同じ request_id）：
    //   そのあとで一時停止・受付の方法の切り替えがあっても、最初の受付と同じ「記録しました」を返す（「記録されませんでした」にしない）
    //   新しい受付（別の request_id）は、ふだんどおり一時停止で断る
    public function test_resent_card_only_touch_keeps_first_result_after_pause_or_mode_change(): void
    {
        $this->camera->updateCheckinState(CheckinMode::Card);
        $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        $touch = ['idm' => '0123456789ABCDEF', 'request_id' => (string) Str::uuid()];

        $this->postJson(route('camera.checkin.card'), $touch)->assertOk()->assertJsonPath('result', 'recorded');

        $this->camera->updateCheckinState(paused: true);
        $this->postJson(route('camera.checkin.card'), $touch)->assertOk()->assertJsonPath('result', 'recorded');
        $this->postJson(route('camera.checkin.card'), ['request_id' => (string) Str::uuid()] + $touch)
            ->assertOk()->assertJsonPath('result', 'paused');

        $this->camera->updateCheckinState(CheckinMode::Face, paused: false);
        $this->postJson(route('camera.checkin.card'), $touch)->assertOk()->assertJsonPath('result', 'recorded');

        $this->assertSame(1, CardRead::query()->count());
        $this->assertSame(1, Attendance::query()->where('student_id', $this->student->id)->count());
    }

    // 入校証＋顔認証のタッチの送り直しは、あとで入校証のみに切り替わっていても、入校証だけで記録しない（最初のタッチと同じ扱い）
    public function test_resent_card_face_touch_is_not_recorded_as_card_only(): void
    {
        $this->camera->updateCheckinState(CheckinMode::CardFace);
        $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        $touch = ['idm' => '0123456789ABCDEF', 'request_id' => (string) Str::uuid()];

        $this->postJson(route('camera.checkin.card'), $touch)->assertOk()->assertJsonPath('result', 'ready');

        $this->camera->updateCheckinState(CheckinMode::Card);
        $this->postJson(route('camera.checkin.card'), $touch)->assertOk()->assertJsonPath('result', 'ready');

        $this->assertFalse(CardRead::query()->sole()->card_only);
        $this->assertSame(0, Attendance::query()->count());
    }

    // 顔認証の送り直し（同じ request_id・同じ中身）も、一時停止・受付の方法の切り替えのあとで「記録しました」を返す
    public function test_resent_face_checkin_keeps_first_result_after_pause_or_mode_change(): void
    {
        $this->camera->updateCheckinState(CheckinMode::Face);
        $payload = $this->facePayload();

        $this->postJson(route('camera.checkin.store'), $payload)->assertOk()->assertJsonPath('result', 'recorded');

        $this->camera->updateCheckinState(paused: true);
        $this->postJson(route('camera.checkin.store'), $payload)->assertOk()->assertJsonPath('result', 'recorded');
        $this->postJson(route('camera.checkin.store'), $this->facePayload())->assertOk()->assertJsonPath('result', 'paused');

        $this->camera->updateCheckinState(CheckinMode::CardFace, paused: false);
        $this->postJson(route('camera.checkin.store'), $payload)->assertOk()->assertJsonPath('result', 'recorded');

        $this->assertSame(1, Attendance::query()->where('student_id', $this->student->id)->count());
    }

    // 同じ request_id が、別の入校証のタッチで使われたら 409（タッチの記録も増やさない）
    public function test_request_id_reused_for_another_card_is_conflict(): void
    {
        $this->camera->updateCheckinState(CheckinMode::CardFace);
        $this->student->cards()->create(['idm' => '0123456789ABCDEF', 'is_active' => true]);
        $other = $this->studentOf($this->subject);
        $other->cards()->create(['idm' => 'FEDCBA9876543210', 'is_active' => true]);
        $requestId = (string) Str::uuid();

        $this->postJson(route('camera.checkin.card'), ['idm' => '0123456789ABCDEF', 'request_id' => $requestId])
            ->assertOk()->assertJsonPath('result', 'ready');
        $this->postJson(route('camera.checkin.card'), ['idm' => 'FEDCBA9876543210', 'request_id' => $requestId])
            ->assertConflict()
            ->assertJsonPath('message', 'この受付のキー（request_id）は、別の受付で使われています。ページを再読み込みしてください。');

        $this->assertSame(1, CardRead::query()->count());
    }

    // クラスのある授業で、授業の年度に在籍していてクラスだけ未定の生徒も、この教室のカメラで受け付ける
    //   （以前は「在籍がない生徒」だけをクラス未定としていたため、受講者にならなかった）
    public function test_unassigned_student_of_class_subject_is_accepted(): void
    {
        [$classSubject, $inClass] = $this->classSubjectHere();
        $unassigned = $this->studentOf($classSubject); // 2026年度に在籍・クラス未定

        $ids = app(ClassroomAttendees::class)->at($this->camera->classroom_id, CarbonImmutable::parse(self::TODAY.' 08:35'))->studentIds();

        $this->assertContains($inClass->id, $ids);
        $this->assertContains($unassigned->id, $ids);
    }

    // 受講生の行があっても、授業の年度に在籍していない生徒は受け付けない
    public function test_student_not_enrolled_in_subject_year_is_not_accepted(): void
    {
        [$classSubject] = $this->classSubjectHere();
        $notEnrolled = StudentFactory::new()->create();
        $classSubject->students()->attach($notEnrolled->id);

        $ids = app(ClassroomAttendees::class)->at($this->camera->classroom_id, CarbonImmutable::parse(self::TODAY.' 08:35'))->studentIds();

        $this->assertNotContains($notEnrolled->id, $ids);
    }

    public function test_attendees_are_only_students_taking_open_lessons_here(): void
    {
        $attendees = app(ClassroomAttendees::class);

        $now = $attendees->at($this->camera->classroom_id, CarbonImmutable::parse(self::TODAY.' 08:35'));
        $this->assertSame([$this->student->id], $now->studentIds());
        $this->assertCount(1, $now->slotsFor($this->student->id));

        // 受付時間の外（1限の受付が終わったあと）には、だれもいない
        $later = $attendees->at($this->camera->classroom_id, CarbonImmutable::parse(self::TODAY.' 12:00'));
        $this->assertSame([], $later->studentIds());
    }

    // 顔認証の画面が送る値（使い捨ての値は、この試験では確かめない）
    /** @return array<string, mixed> */
    private function facePayload(): array
    {
        return [
            'model_version' => config('face.model_version'),
            'embedding' => $this->capture($this->student),
            'real' => 0.99,
            'live' => 0.99,
            'request_id' => (string) Str::uuid(),
        ];
    }

    // クラスのある授業（水曜 1限。クラスの行の教室が、このカメラの教室）と、そのクラスの生徒
    /** @return array{0: Subject, 1: Student} */
    private function classSubjectHere(): array
    {
        $classSubject = $this->wednesdaySubject();
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $classSubject->schoolClasses()->attach($class->id);
        $classSubject->schedules()->sole()->rooms()->create(['school_class_id' => $class->id, 'classroom_id' => $this->camera->classroom_id]);

        return [$classSubject, $this->studentOf($classSubject, $class->id)];
    }
}
