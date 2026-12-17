<?php

declare(strict_types=1);

namespace Tests\Feature\Checkin;

use App\Enums\CheckinMode;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Checkin\ClassroomAttendees;
use Carbon\CarbonImmutable;
use Database\Factories\ClassroomFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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