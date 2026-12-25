<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Exceptions\AlreadyRegistered;
use App\Models\Camera;
use App\Models\FaceSample;
use App\Models\Student;
use App\Models\Teacher;
use Database\Factories\ClassroomFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

// 入力のチェックのあと・保存の前に、ほかの画面から同じものが登録されたら、500 ではなく、入力を残して前の画面に戻す（AlreadyRegistered）
class ConcurrentRegistrationTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();
        Exceptions::fake();
    }

    public function test_student_form_keeps_the_input(): void
    {
        $this->registerFirst(Student::class, fn () => DB::table('students')->insert(['name' => '先', 'furigana' => 'サキ', 'student_number' => 'S999']));
        $form = route('admin.students.create', ['year' => 2026]);
        $input = ['name' => 'あと', 'furigana' => 'アト', 'student_number' => 'S999', 'department_id' => DepartmentFactory::new()->create()->id, 'grade' => 1, 'is_active' => '1', 'subjects_before' => '{"ids":[]}', 'form_end' => '1'];

        $this->from($form)->post(route('admin.students.store', ['year' => 2026]), $input)
            ->assertRedirect($form)
            ->assertSessionHas('error', AlreadyRegistered::MESSAGE)
            ->assertSessionHas('_old_input.name', 'あと');
        $this->assertSame(0, Student::query()->count()); // 保存はしていない（テストでは「先」の行も、同じトランザクションの中なので一緒に取り消される）
        Exceptions::assertReported(UniqueConstraintViolationException::class); // ログには残る

        // もう一度保存すると、どの項目が重なっているかが出る
        DB::table('students')->insert(['name' => '先', 'furigana' => 'サキ', 'student_number' => 'S999']);
        $this->from($form)->post(route('admin.students.store', ['year' => 2026]), $input)->assertSessionHasErrors('student_number');
    }

    // 一斉追加（INSERT をまとめて出す。イベントは出ない）・教師・カメラ。パスワードは、前回の入力に残さない
    public function test_bulk_teacher_and_camera_forms(): void
    {
        $post = fn (string $route, array $input) => $this->from('/admin/form')->post(route($route, ['year' => 2026]), $input + ['form_end' => '1'])
            ->assertRedirect('/admin/form')->assertSessionHas('error', AlreadyRegistered::MESSAGE)->assertSessionMissing('_old_input.password');

        $inserted = false;
        DB::beforeExecuting(function (string $sql) use (&$inserted): void {
            if (! $inserted && str_starts_with($sql, 'insert into') && str_contains($sql, 'students')) {
                $inserted = true;
                DB::table('students')->insert(['name' => '先', 'furigana' => 'サキ', 'student_number' => 'B2']);
            }
        });
        $post('admin.students.bulk.store', ['department_id' => DepartmentFactory::new()->create()->id, 'grade' => 1, 'students' => [
            ['name' => 'あ', 'furigana' => 'ア', 'student_number' => 'B1'], ['name' => 'い', 'furigana' => 'イ', 'student_number' => 'B2'],
        ]])->assertSessionHas('_old_input.students.1.student_number', 'B2');
        $this->assertSame(0, Student::query()->where('student_number', 'B1')->count()); // 1人も登録しない

        $this->registerFirst(Teacher::class, fn () => Teacher::withoutEvents(fn () => TeacherFactory::new()->create(['login_id' => 'same_id'])));
        $post('admin.teachers.store', ['name' => '教師', 'login_id' => 'same_id', 'password' => 'password-123', 'password_confirmation' => 'password-123', 'can_login' => '1']);

        $room = ClassroomFactory::new()->create()->id;
        $this->registerFirst(Camera::class, fn () => Camera::withoutEvents(fn () => Camera::query()->create(['classroom_id' => $room, 'login_id' => 'camera_a', 'password' => 'password-123'])));
        $post('admin.cameras.store', ['classroom_id' => $room, 'login_id' => 'camera_b', 'password' => 'password-123', 'password_confirmation' => 'password-123', 'can_login' => '1']);
    }

    // JSON の返事は変えない（受付の端末は、500 なら送り直す）
    public function test_json_requests_are_left_as_they_are(): void
    {
        $student = $this->studentOf();
        FaceSample::creating(static fn () => throw new UniqueConstraintViolationException('testing', 'insert', [], new \PDOException('duplicate')));
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($image);
        $sample = ['embedding' => array_fill(0, 1024, 0.1), 'image' => 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean())];

        $this->postJson(route('admin.faces.store', $student), ['model_version' => config('face.model_version'), 'samples' => array_fill(0, 5, $sample)])->assertInternalServerError();
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    private function registerFirst(string $model, \Closure $insert): void
    {
        $done = false;
        $model::creating(static function () use (&$done, $insert): void {
            if (! $done) {
                $done = true;
                $insert();
            }
        });
    }
}
