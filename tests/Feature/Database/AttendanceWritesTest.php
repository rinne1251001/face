<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ManualChange;
use App\Actions\Checkin\RecordAttendance;
use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\LessonSlot;
use App\Services\CheckinWindow;
use Carbon\CarbonImmutable;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 出席の書き込みの、データベースごとの動き（ApplyManualChanges・RecordAttendance）
 *
 * RefreshDatabase はテスト全体を1つのトランザクションで包むので、
 *   ・ApplyManualChanges の READ COMMITTED（トランザクションの外でだけ付ける）が一度も実行されない
 *   ・createOrFirst の「一意制約違反 → 読み直し」が、本番と違うトランザクションの中で動く
 * そのため、このクラスだけ DatabaseMigrations（テストごとに作り直し、トランザクションで包まない）にする
 * MySQL・MariaDB 専用の動きなので、CI では MariaDB でも動かす（.github/workflows/tests.yml）
 */
class AttendanceWritesTest extends TestCase
{
    use BuildsSchool;
    use DatabaseMigrations;

    private Teacher $teacher;

    private Subject $subject;

    private Student $student;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool();
        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->student = $this->studentOf($this->subject);
        $this->today = CarbonImmutable::parse(self::TODAY);
    }

    public function test_manual_changes_use_read_committed_only_on_mysql(): void
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $count = app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Present)], $this->teacher, $this->today);

        $this->assertSame(1, $count);
        $issued = collect($statements)->contains(fn (string $sql): bool => str_contains($sql, 'READ COMMITTED'));
        $this->assertSame(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true), $issued);
    }

    public function test_manual_changes_create_update_and_delete_with_audit_log(): void
    {
        $apply = app(ApplyManualChanges::class);

        $apply->handle([$this->change(AttendanceStatus::Late)], $this->teacher, $this->today);
        $this->assertSame(AttendanceStatus::Late, Attendance::query()->sole()->status);

        $apply->handle([$this->change(AttendanceStatus::Excused)], $this->teacher, $this->today);
        $this->assertSame(AttendanceStatus::Excused, Attendance::query()->sole()->status);

        $this->assertSame(0, $apply->handle([$this->change(AttendanceStatus::Excused)], $this->teacher, $this->today)); // 変わらなければ数えない

        $apply->handle([$this->change(null)], $this->teacher, $this->today);
        $this->assertSame(0, Attendance::query()->count());

        $this->assertSame(
            [[null, 'late'], ['late', 'excused'], ['excused', null]],
            AttendanceChange::query()->orderBy('id')->get()->map(fn (AttendanceChange $c) => [$c->before_status, $c->after_status])->all(),
        );
    }

    public function test_checkin_on_existing_record_reads_it_back_without_error(): void
    {
        // 先に手動で記録されている（一意索引 student_id・subject_id・date・period が同じ行）
        app(ApplyManualChanges::class)->handle([$this->change(AttendanceStatus::Absent)], $this->teacher, $this->today);

        // あとから届いた受付は、createOrFirst の「一意制約違反 → 読み直し」で、先の記録を返す（上書きしない）
        $outcome = app(RecordAttendance::class)->handle(
            $this->student,
            [new LessonSlot($this->subject, 1, CheckinWindow::for($this->today, 1))],
            AttendanceMethod::Face,
            app(CheckinTime::class)->resolve(null, CarbonImmutable::now()),
            (string) Str::uuid(),
            ['teacher_id' => $this->teacher->id],
        );

        $this->assertSame([], $outcome->recorded);
        $this->assertCount(1, $outcome->existing);
        $this->assertSame(AttendanceStatus::Absent, Attendance::query()->sole()->status);
    }

    private function change(?AttendanceStatus $status): ManualChange
    {
        return new ManualChange(studentId: $this->student->id, subjectId: $this->subject->id, period: 1, status: $status);
    }
}