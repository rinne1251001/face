<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Enrollment;
use App\Models\Student;
use App\Services\Face\FaceIndexVersion;
use Database\Factories\DepartmentFactory;
use Database\Factories\SchoolClassFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 生徒の一括登録（Admin\StudentController::bulkStore）
 *   1行ずつ create() せず、まとめて INSERT する（200人でも、書き込みの SQL は数回）
 *   モデルのイベントを通らないので、作成日時・照合の対象外にした日時・照合の索引の版も、ここで入っているかを確かめる
 */
class StudentBulkStoreTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool();
        $this->actingAsAdmin();
    }

    public function test_bulk_store_creates_students_enrollments_and_subjects(): void
    {
        $department = DepartmentFactory::new()->create(['years' => 2]);
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '1T1']);
        $subjects = [$this->wednesdaySubject(), $this->wednesdaySubject()];
        $versionBefore = app(FaceIndexVersion::class)->current();

        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = [
                'name' => "生徒 {$i}",
                'furigana' => 'セイト',
                'student_number' => sprintf('B%04d', $i),
                'school_class_id' => $i <= 30 ? $class->id : '',
                'attend_number' => $i <= 30 ? (string) $i : '',
            ];
        }

        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*insert/i', $query->sql) === 1) {
                $writes++;
            }
        });

        $this->post(route('admin.students.bulk.store'), [
            'year' => 2026,
            'department_id' => $department->id,
            'grade' => 1,
            'students' => $rows,
            'subject_ids' => array_map(fn ($subject) => $subject->id, $subjects),
            'is_active' => '0',
            'form_end' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.students.index', ['year' => 2026]));

        $this->assertSame(120, Student::query()->count());
        $this->assertSame(120, Enrollment::query()->where('academic_year_id', $this->year->id)->count());
        $this->assertSame(30, Enrollment::query()->where('school_class_id', $class->id)->count());
        $this->assertSame(240, DB::table('student_subject')->count());

        // insert() はモデルのイベントを通らないので、ここで入れたもの
        $student = Student::query()->where('student_number', 'B0001')->sole();
        $this->assertFalse($student->is_active);
        $this->assertNotNull($student->deactivated_at); // 照合の対象から外した日時（Student::booted() が入れていたもの）
        $this->assertNotNull($student->created_at);
        $this->assertSame('1', Enrollment::query()->where('student_id', $student->id)->value('attend_number'));
        $this->assertGreaterThan($versionBefore, app(FaceIndexVersion::class)->current()); // 照合の索引の版

        // 書き込みは「生徒・在籍・受講」を1回ずつ（と、照合の索引の版の行を作る1回）。以前は1人につき3回以上
        $this->assertLessThanOrEqual(5, $writes);
    }
}
