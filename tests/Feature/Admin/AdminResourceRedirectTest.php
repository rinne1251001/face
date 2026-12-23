<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Camera;
use App\Models\Classroom;
use App\Models\Department;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Models\Teacher;
use Database\Factories\ClassroomFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 管理画面の各 resource の登録（store）・保存（update）が、302 でその詳細画面（show）へ移り、詳細画面が開けるか
 *   以前、移る先を index から show に変えたときに、どのデータかを渡し忘れて、保存したあとが 500 になっていた
 *   （データは保存されているのにエラー画面が出るので、もう一度送信されて重複登録が起きやすい）
 */
class AdminResourceRedirectTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();
    }

    public function test_subject_store_and_update_redirect_to_show(): void
    {
        $teacher = TeacherFactory::new()->create();
        $payload = [
            'year' => 2026,
            'name' => 'テスト授業',
            'grade' => 1,
            'teacher_ids' => [$teacher->id],
            'days' => [self::WEDNESDAY],
            'schedules' => [self::WEDNESDAY => ['period_start' => 1, 'period_end' => 2]],
            'form_end' => '1',
        ];

        $response = $this->post(route('admin.subjects.store'), $payload);
        $subject = Subject::query()->where('name', 'テスト授業')->sole();
        $this->assertRedirectsToShow($response, route('admin.subjects.show', [$subject, 'year' => 2026]));
        $this->assertSame([1, 2], [$subject->schedules()->sole()->period_start, $subject->schedules()->sole()->period_end]);
        $this->assertSame([$teacher->id], $subject->teachers()->pluck('teachers.id')->all());

        $response = $this->put(route('admin.subjects.update', $subject), ['name' => '名前を変えた授業'] + $payload);
        $this->assertRedirectsToShow($response, route('admin.subjects.show', [$subject, 'year' => 2026]));
        $this->assertSame('名前を変えた授業', $subject->fresh()?->name);
    }

    public function test_teacher_store_and_update_redirect_to_show(): void
    {
        $payload = ['year' => 2026, 'name' => '山田 太郎', 'login_id' => 'yamada_t', 'password' => 'password123', 'password_confirmation' => 'password123', 'can_login' => '1'];

        $response = $this->post(route('admin.teachers.store'), $payload);
        $teacher = Teacher::query()->where('login_id', 'yamada_t')->sole();
        $this->assertRedirectsToShow($response, route('admin.teachers.show', [$teacher, 'year' => 2026]));

        $response = $this->put(route('admin.teachers.update', $teacher), ['name' => '山田 次郎', 'password' => '', 'password_confirmation' => ''] + $payload);
        $this->assertRedirectsToShow($response, route('admin.teachers.show', [$teacher, 'year' => 2026]));
        $this->assertSame('山田 次郎', $teacher->fresh()?->name);
    }

    public function test_class_store_and_update_redirect_to_show(): void
    {
        $payload = ['year' => 2026, 'name' => '1T1', 'grade' => 1];

        $response = $this->post(route('admin.classes.store'), $payload);
        $class = SchoolClass::query()->where('name', '1T1')->sole();
        $this->assertRedirectsToShow($response, route('admin.classes.show', [$class, 'year' => 2026]));

        $response = $this->put(route('admin.classes.update', $class), ['name' => '1T2', 'subjects_before' => '{}'] + $payload);
        $this->assertRedirectsToShow($response, route('admin.classes.show', [$class, 'year' => 2026]));
        $this->assertSame('1T2', $class->fresh()?->name);
    }

    public function test_student_store_and_update_redirect_to_show(): void
    {
        $department = DepartmentFactory::new()->create(['years' => 2]);
        $payload = [
            'year' => 2026,
            'name' => '佐藤 花子',
            'furigana' => 'サトウ ハナコ',
            'student_number' => 'S0001',
            'department_id' => $department->id,
            'grade' => 1,
            'is_active' => '1',
        ];

        $response = $this->post(route('admin.students.store'), $payload);
        $student = Student::query()->where('student_number', 'S0001')->sole();
        $this->assertRedirectsToShow($response, route('admin.students.show', [$student, 'year' => 2026]));

        $response = $this->put(route('admin.students.update', $student), ['name' => '佐藤 春子', 'subjects_before' => '{}'] + $payload);
        $this->assertRedirectsToShow($response, route('admin.students.show', [$student, 'year' => 2026]));
        $this->assertSame('佐藤 春子', $student->fresh()?->name);
    }

    public function test_room_store_and_update_redirect_to_show(): void
    {
        $response = $this->post(route('admin.rooms.store'), ['name' => '501教室', 'floor' => 5]);
        $room = Classroom::query()->where('name', '501教室')->sole();
        $this->assertRedirectsToShow($response, route('admin.rooms.show', $room));

        $response = $this->put(route('admin.rooms.update', $room), ['name' => '502教室', 'floor' => 5]);
        $this->assertRedirectsToShow($response, route('admin.rooms.show', $room));
        $this->assertSame('502教室', $room->fresh()?->name);
    }

    public function test_department_store_and_update_redirect_to_show(): void
    {
        $response = $this->post(route('admin.departments.store'), ['name' => '情報学科', 'years' => 2]);
        $department = Department::query()->where('name', '情報学科')->sole();
        $this->assertRedirectsToShow($response, route('admin.departments.show', $department));

        $response = $this->put(route('admin.departments.update', $department), ['name' => '情報システム学科', 'years' => 3]);
        $this->assertRedirectsToShow($response, route('admin.departments.show', $department));
        $this->assertSame(3, $department->fresh()?->years);
    }

    public function test_camera_store_and_update_redirect_to_show(): void
    {
        $room = ClassroomFactory::new()->create();
        $payload = ['classroom_id' => $room->id, 'login_id' => 'camera_501', 'password' => 'password123', 'password_confirmation' => 'password123', 'can_login' => '1'];

        $response = $this->post(route('admin.cameras.store'), $payload);
        $camera = Camera::query()->where('login_id', 'camera_501')->sole();
        $this->assertRedirectsToShow($response, route('admin.cameras.show', $camera));

        $response = $this->put(route('admin.cameras.update', $camera), ['login_id' => 'camera_502', 'password' => '', 'password_confirmation' => ''] + $payload);
        $this->assertRedirectsToShow($response, route('admin.cameras.show', $camera));
        $this->assertSame('camera_502', $camera->fresh()?->login_id);
    }

    public function test_card_store_and_update_redirect_to_show(): void
    {
        $student = $this->studentOf();

        $response = $this->post(route('admin.cards.store'), ['student_id' => $student->id, 'idm' => '01:23:45:67:89:ab:cd:ef', 'is_active' => '1']);
        $card = StudentCard::query()->forIdm('0123456789ABCDEF')->sole();
        $this->assertRedirectsToShow($response, route('admin.cards.show', $card));

        $response = $this->put(route('admin.cards.update', $card), ['student_id' => $student->id, 'idm' => '0123456789ABCDEF']);
        $this->assertRedirectsToShow($response, route('admin.cards.show', $card));
        $this->assertFalse($card->fresh()?->is_active); // チェックを外すと送られてこない → 停止
    }

    public function test_class_show_lists_the_new_class_for_its_year(): void
    {
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '2T1']);

        $this->get(route('admin.classes.show', [$class, 'year' => 2026]))->assertOk()->assertSee('2T1');
    }

    // 302 で詳細画面へ移り、エラーがなく、移った先の画面が開ける
    private function assertRedirectsToShow(TestResponse $response, string $showUrl): void
    {
        $response->assertSessionHasNoErrors();
        $response->assertRedirect($showUrl);
        $this->get($showUrl)->assertOk();
    }
}
