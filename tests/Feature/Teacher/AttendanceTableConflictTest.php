<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Student;
use App\Models\Subject;
use Database\Factories\SchoolClassFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 出欠の表（担当授業・担任のクラス）を開いているあいだに、受付が記録を入れたとき
 *   画面に出ていた出欠（before）と、いまの記録が違うセルは反映せず、どのセルかを先生に知らせる
 */
class AttendanceTableConflictTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Subject $subject;

    private Student $student;

    private Student $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('09:10:00');
    }

    public function test_subject_table_reports_cells_changed_by_checkin(): void
    {
        $this->subject = $this->wednesdaySubject($this->actingAsTeacher());
        $this->student = $this->studentOf($this->subject);
        $this->other = $this->studentOf($this->subject);
        $before = $this->shownIn($this->get(route('teacher.subjects.attendance', $this->subject)));
        $this->assertSame(['none', 'none'], array_values($before));

        $this->recordPresent(); // 画面を開いたあとで、受付が出席を記録した
        $this->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => self::TODAY,
            'before' => json_encode($before),
            'statuses' => [$this->student->id => [1 => 'absent'], $this->other->id => [1 => 'absent']],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('status', '出欠を1件変更しました。')
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, "{$this->student->name} 1限（いまは出席）")
                && ! str_contains($message, $this->other->name));

        $this->assertSame(AttendanceStatus::Present, Attendance::query()->where('student_id', $this->student->id)->sole()->status);
        $this->assertSame(AttendanceStatus::Absent, Attendance::query()->where('student_id', $this->other->id)->sole()->status);
    }

    public function test_class_table_reports_cells_changed_by_checkin(): void
    {
        $teacher = $this->actingAsTeacher();
        $class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $class->teachers()->attach($teacher->id);
        $this->subject = $this->wednesdaySubject();
        $this->student = $this->studentOf($this->subject, $class->id);
        $before = $this->shownIn($this->get(route('teacher.classes.show', $class)));
        $this->assertSame(["{$this->student->id}-{$this->subject->id}-1" => 'none'], $before);

        $this->recordPresent();
        $this->put(route('teacher.classes.attendance.update', $class), [
            'date' => self::TODAY,
            'before' => json_encode($before),
            'statuses' => [$this->student->id => [$this->subject->id => [1 => 'absent']]],
        ])->assertSessionHasNoErrors()->assertSessionHas('error')->assertSessionMissing('status');

        $this->assertSame(AttendanceStatus::Present, Attendance::query()->sole()->status);
    }

    // 変える前の出欠を送ってこない古い画面からは、反映しない
    public function test_old_screen_without_shown_statuses_is_rejected(): void
    {
        $this->subject = $this->wednesdaySubject($this->actingAsTeacher());
        $this->student = $this->studentOf($this->subject);

        $this->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => self::TODAY,
            'statuses' => [$this->student->id => [1 => 'absent']],
        ])->assertSessionHasErrors('statuses');

        $this->assertSame(0, Attendance::query()->count());
    }

    private function recordPresent(): void
    {
        Attendance::query()->create([
            'student_id' => $this->student->id,
            'subject_id' => $this->subject->id,
            'date' => self::TODAY,
            'period' => 1,
            'status' => AttendanceStatus::Present,
            'method' => AttendanceMethod::Face,
        ]);
    }

    /** @return array<string, string> 画面の hidden の before */
    private function shownIn(TestResponse $page): array
    {
        $page->assertOk();
        $this->assertSame(1, preg_match('/name="before"[^>]*value="([^"]*)"/', (string) $page->getContent(), $m));

        return (array) json_decode(html_entity_decode($m[1]), true, flags: JSON_THROW_ON_ERROR);
    }
}
