<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\AcademicYear;
use App\Models\Admin;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Database\Factories\AcademicYearFactory;
use Database\Factories\EnrollmentFactory;
use Database\Factories\StudentFactory;
use Database\Factories\SubjectFactory;
use Database\Factories\TeacherFactory;

/**
 * テストで使う学校のデータ（年度・授業・教師・生徒）を作る
 *   日付は 2026年度の水曜日（2026-12-16。祝日ではない）。1限の受付時間（8:30〜9:50）の中の 8:35 にしておく
 */
trait BuildsSchool
{
    protected const TODAY = '2026-12-16';     // 水曜日

    protected const WEDNESDAY = 3;            // Subject::DAYS の水曜

    protected AcademicYear $year;

    // 2026年度を作り、時刻を 2026-12-16 08:35 に止める
    protected function setUpSchool(string $time = '08:35:00'): void
    {
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' '.$time, config('app.timezone')));
        $this->year = AcademicYearFactory::new()->create(['year' => 2026]); // 2026-04-01 〜 2027-03-31
    }

    protected function actingAsAdmin(): Admin
    {
        $admin = Admin::query()->create(['login_id' => 'admin_test', 'password' => 'password123']);
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    protected function actingAsTeacher(?Teacher $teacher = null): Teacher
    {
        $teacher ??= TeacherFactory::new()->create();
        $this->actingAs($teacher, 'teacher');

        return $teacher;
    }

    // 水曜の $periodStart〜$periodEnd 限の授業（担当教師を付ける）
    protected function wednesdaySubject(?Teacher $teacher = null, int $periodStart = 1, int $periodEnd = 1): Subject
    {
        $subject = SubjectFactory::new()->create(['academic_year_id' => $this->year->id]);
        $subject->schedules()->create(['day_of_week' => self::WEDNESDAY, 'period_start' => $periodStart, 'period_end' => $periodEnd]);
        if ($teacher !== null) {
            $subject->teachers()->attach($teacher->id);
        }

        return $subject;
    }

    // 2026年度に在籍する生徒（クラス未定。$subject を渡すと受講生にする）
    protected function studentOf(?Subject $subject = null, ?int $classId = null): Student
    {
        $student = StudentFactory::new()->create();
        EnrollmentFactory::new()->create([
            'student_id' => $student->id,
            'academic_year_id' => $this->year->id,
            'school_class_id' => $classId,
        ]);
        $subject?->students()->attach($student->id);

        return $student;
    }
}
