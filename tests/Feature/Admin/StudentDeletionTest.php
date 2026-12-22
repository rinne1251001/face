<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\Student;
use Database\Factories\AttendanceFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 出席記録がある生徒は削除できない（授業の削除と同じ。出席記録は監査のために残す）
 *   画面からの削除は断り、データベースでも attendances.student_id の restrictOnDelete で断る
 */
class StudentDeletionTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool();
        $this->actingAsAdmin();
    }

    public function test_student_with_attendance_is_not_deleted(): void
    {
        $subject = $this->wednesdaySubject();
        $student = $this->studentOf($subject);
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => $subject->id, 'date' => self::TODAY]);

        $this->from(route('admin.students.edit', $student))
            ->delete(route('admin.students.destroy', [$student, 'year' => 2026]))
            ->assertRedirect(route('admin.students.edit', $student))
            ->assertSessionHas('error');

        $this->assertModelExists($student);
        $this->assertSame(1, Attendance::query()->where('student_id', $student->id)->count());
    }

    public function test_student_without_attendance_is_deleted(): void
    {
        $student = $this->studentOf($this->wednesdaySubject());

        $this->delete(route('admin.students.destroy', [$student, 'year' => 2026]))
            ->assertRedirect(route('admin.students.index', ['year' => 2026]))
            ->assertSessionHas('status');

        $this->assertModelMissing($student);
    }

    public function test_database_refuses_to_delete_student_with_attendance(): void
    {
        $subject = $this->wednesdaySubject();
        $student = $this->studentOf($subject);
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => $subject->id, 'date' => self::TODAY]);

        $this->expectException(QueryException::class);

        Student::query()->whereKey($student->id)->delete(); // 画面を通らない削除（外部キー制約で断られる）
    }
}
