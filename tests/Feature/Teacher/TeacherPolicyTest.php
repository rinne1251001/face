<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Models\Attendance;
use Database\Factories\SchoolClassFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 教師の画面の認可（App\Policies）
 *   担当でない授業・受け持ちでないクラスは 403。担当・受け持ちなら開ける
 */
class TeacherPolicyTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
    }

    /** @return array<string, array{string, string}> 名前 => [メソッド, ルート名] */
    public static function subjectRoutes(): array
    {
        return [
            '授業の詳細' => ['get', 'teacher.subjects.show'],
            '出席一覧' => ['get', 'teacher.subjects.attendance'],
            '出席一覧の変更' => ['put', 'teacher.subjects.attendance.update'],
            '要確認の確認' => ['post', 'teacher.subjects.attendance.review'],
            '受付の画面' => ['get', 'teacher.checkin.show'],
            '使い捨ての値' => ['post', 'teacher.checkin.challenges'],
            '入校証' => ['post', 'teacher.checkin.card'],
            '顔認証' => ['post', 'teacher.checkin.store'],
            '授業の分析' => ['get', 'teacher.analyses.subject'],
        ];
    }

    #[DataProvider('subjectRoutes')]
    public function test_teacher_cannot_use_other_teachers_subject(string $method, string $route): void
    {
        $subject = $this->wednesdaySubject(TeacherFactory::new()->create()); // ほかの先生の授業
        $this->actingAsTeacher();

        $this->json($method, route($route, $subject), ['date' => self::TODAY, 'period' => 1, 'request_id' => (string) Str::uuid(), 'idm' => '0123456789ABCDEF'])
            ->assertForbidden();
        $this->assertSame(0, Attendance::query()->count());
    }

    public function test_assigned_teacher_can_open_subject_pages(): void
    {
        $teacher = TeacherFactory::new()->create();
        $subject = $this->wednesdaySubject($teacher);
        $this->studentOf($subject);
        $this->actingAsTeacher($teacher);

        $this->get(route('teacher.subjects.show', $subject))->assertOk();
        $this->get(route('teacher.subjects.attendance', $subject))->assertOk();
        $this->get(route('teacher.checkin.show', [$subject, 'period' => 1]))->assertOk();
    }

    public function test_teacher_cannot_open_other_class(): void
    {
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $this->actingAsTeacher();

        $this->get(route('teacher.classes.show', $class))->assertForbidden();
        $this->put(route('teacher.classes.attendance.update', $class), ['date' => self::TODAY])->assertForbidden();
        $this->post(route('teacher.classes.attendance.review', $class), ['date' => self::TODAY])->assertForbidden();
        $this->get(route('teacher.analyses.class', $class))->assertForbidden();
    }

    public function test_homeroom_teacher_can_open_class(): void
    {
        $teacher = TeacherFactory::new()->create();
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $class->teachers()->attach($teacher->id);
        $this->actingAsTeacher($teacher);

        $this->get(route('teacher.classes.show', $class))->assertOk();
    }

    public function test_teacher_cannot_view_analysis_of_unrelated_student(): void
    {
        $student = $this->studentOf($this->wednesdaySubject(TeacherFactory::new()->create()));
        $this->actingAsTeacher();

        $this->get(route('teacher.analyses.student', $student))->assertForbidden();
    }

    public function test_guest_is_sent_to_login(): void
    {
        $subject = $this->wednesdaySubject(TeacherFactory::new()->create());

        $this->get(route('teacher.subjects.attendance', $subject))->assertRedirect(route('teacher.login'));
    }
}
