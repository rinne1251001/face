<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\RemoteLink;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\AttendanceStats;
use Carbon\CarbonImmutable;
use Database\Factories\SchoolClassFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * コマの受付が終わったか（LessonClosing）：記録がない受講生を「欠席」として扱ってよいか
 *   教室のカメラの受付時間と、そのコマの出席URLの受付時間が、どちらも終わったら「終わった」
 *   分析（AttendanceStats）・担当授業の出席一覧・担任のクラスの表が、同じ判定を使う
 *
 * 2026-12-16（水）。国語は水曜1限（カメラの受付は 9:50 まで）。出席URL は 10:00〜10:05
 *   教室の生徒は 1限に出席の記録がある（コマは行われた）。在宅の生徒は、まだ記録がない
 */
class LessonClosingTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Teacher $teacher;

    private Subject $subject;

    private SchoolClass $class;

    private Student $atHome;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('09:55:00');

        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $this->class->teachers()->attach($this->teacher->id);
        $this->subject->schoolClasses()->attach($this->class->id);

        $inClass = $this->studentOf($this->subject, $this->class->id);
        $this->atHome = $this->studentOf($this->subject, $this->class->id);
        Attendance::query()->create([
            'student_id' => $inClass->id,
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'status' => AttendanceStatus::Present,
            'method' => AttendanceMethod::Face,
        ]);

        $this->actingAsTeacher($this->teacher);
    }

    // 出席URLがなければ、これまでどおりカメラの受付の終わり（9:50）で欠席になる
    public function test_without_a_link_the_camera_window_decides(): void
    {
        $this->assertSame(1, $this->absencesOfStudentAtHome());
        $this->assertTrue($this->attendanceListSaysAbsent());
        $this->assertTrue($this->classTableSaysAbsent());
    }

    // 出席URLの受付（10:00〜10:05）が終わるまでは、欠席にしない（9:55・10:05）。10:06 からは欠席
    public function test_link_closing_after_the_period_keeps_students_unrecorded_until_it_closes(): void
    {
        RemoteLink::query()->create([
            'subject_id' => $this->subject->id, 'date' => self::TODAY, 'period' => 1,
            'opens_at' => '10:00', 'closes_at' => '10:05', 'keyword' => 'k', 'teacher_id' => $this->teacher->id,
        ]);

        foreach (['09:55:00', '10:05:59'] as $time) {
            $this->travelTo(CarbonImmutable::parse(self::TODAY.' '.$time));
            $this->assertSame(0, $this->absencesOfStudentAtHome(), $time);
            $this->assertFalse($this->attendanceListSaysAbsent(), $time);
            $this->assertFalse($this->classTableSaysAbsent(), $time);
        }

        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 10:06:00'));
        $this->assertSame(1, $this->absencesOfStudentAtHome());
        $this->assertTrue($this->attendanceListSaysAbsent());
        $this->assertTrue($this->classTableSaysAbsent());
    }

    // 出席URLの受付が、カメラの受付より先に終わるときは、カメラの受付の終わりで決まる
    public function test_link_closing_before_the_camera_window_does_not_close_early(): void
    {
        RemoteLink::query()->create([
            'subject_id' => $this->subject->id, 'date' => self::TODAY, 'period' => 1,
            'opens_at' => '09:00', 'closes_at' => '09:05', 'keyword' => 'k', 'teacher_id' => $this->teacher->id,
        ]);
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 09:30:00'));

        $this->assertSame(0, $this->absencesOfStudentAtHome());
        $this->assertFalse($this->attendanceListSaysAbsent());
    }

    // 分析：在宅の生徒の欠席の数（新しい集計で数える）
    private function absencesOfStudentAtHome(): int
    {
        return (int) app(AttendanceStats::class)->forSubject($this->subject)->where('student_id', $this->atHome->id)->sum('absent');
    }

    // 担当授業の出席一覧：1限の、記録がない生徒を「欠席（記録なし）」と出すか
    private function attendanceListSaysAbsent(): bool
    {
        /** @var array<int, array{absentIfMissing: bool}> $summaries */
        $summaries = $this->get(route('teacher.subjects.attendance', $this->subject))->assertOk()->viewData('summaries');

        return $summaries[1]['absentIfMissing'];
    }

    // 担任のクラスの表：1限の国語を、記録がない生徒を欠席にするコマに入れるか
    private function classTableSaysAbsent(): bool
    {
        /** @var list<string> $closed */
        $closed = $this->get(route('teacher.classes.show', $this->class))->assertOk()->viewData('closedLessons');

        return in_array("{$this->subject->id}-1", $closed, true);
    }
}
