<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Actions\Roster\ChangeTaking;
use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\TimetableVersion;
use Database\Factories\AttendanceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 担当授業の出席一覧：いまの時間割・受講生になくても、出欠の記録がある時限・生徒は、見ることも直すこともできる
 *   水曜1限だった授業を、12/16（水）に木曜2限へ変えた。12/9（水）1限に、$present の出席がある
 */
class PastAttendanceTableTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Teacher $teacher;

    private Subject $subject;

    private Student $present;

    private Student $missing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('17:00:00');
        $this->teacher = $this->actingAsTeacher();
        $this->subject = $this->wednesdaySubject($this->teacher);
        [$this->present, $this->missing] = [$this->studentOf($this->subject), $this->studentOf($this->subject)];
        AttendanceFactory::new()->create(['student_id' => $this->present->id, 'subject_id' => $this->subject->id, 'date' => '2026-12-09', 'period' => 1, 'status' => 'present']);
        $this->subject->schedules()->update(['day_of_week' => 4, 'period_start' => 2, 'period_end' => 2]);
        app(TimetableVersion::class)->bump();
    }

    public function test_past_records_are_shown_and_edited_after_the_timetable_changed(): void
    {
        $page = $this->get($this->url('2026-12-09'))->assertOk()->assertSeeText('1限は、いまの時間割（')->assertSeeText('出欠の記録があるため表示しています');
        $this->assertSame([[1], [1]], [$page->viewData('periods'), $page->viewData('offTimetable')]);
        $this->assertEqualsCanonicalizing([$this->present->id, $this->missing->id], $page->viewData('students')->modelKeys());
        $this->assertSame([1, 1], [$page->viewData('summaries')[1]['counts']['present'], $page->viewData('summaries')[1]['counts']['absent']]);

        $this->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => '2026-12-09',
            'before' => json_encode(["{$this->present->id}-1" => 'present', "{$this->missing->id}-1" => AttendanceStatus::UNRECORDED]),
            'statuses' => [$this->present->id => [1 => 'late'], $this->missing->id => [1 => 'excused']],
        ])->assertSessionHasNoErrors()->assertSessionHas('status', '出欠を2件変更しました。');
        $this->assertSame([AttendanceStatus::Late, AttendanceStatus::Excused], [$this->statusOf($this->present), $this->statusOf($this->missing)]);
    }

    // 「前の授業」「次の授業」でも、記録がある日に移れる。記録も授業もない日は、これまでどおり「授業の日ではありません」
    public function test_recorded_days_are_reachable_and_other_days_have_no_lesson(): void
    {
        $page = $this->get($this->url('2026-12-10'))->assertOk(); // 木曜（いまの時間割の日）
        $this->assertSame([[2], [], '2026-12-09', '2026-12-17'], [
            $page->viewData('periods'), $page->viewData('offTimetable'),
            $page->viewData('prevLessonDate')?->toDateString(), $page->viewData('nextLessonDate')?->toDateString(),
        ]);

        $this->assertFalse($this->get($this->url(self::TODAY))->assertOk()->assertSeeText('この日はこの授業の日ではありません')->viewData('hasLesson'));
        $this->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => self::TODAY, 'before' => json_encode(["{$this->missing->id}-1" => AttendanceStatus::UNRECORDED]), 'statuses' => [$this->missing->id => [1 => 'present']],
        ])->assertSessionHasErrors('statuses');
    }

    // 今日の朝に打刻した生徒が、そのあとで受講をやめた：その時限の記録だけは、今日の表に残る（受付のボタンは、時間割の時限だけで決める）
    public function test_todays_record_of_a_student_who_left_today_stays_in_the_table(): void
    {
        AttendanceFactory::new()->create(['student_id' => $this->present->id, 'subject_id' => $this->subject->id, 'date' => self::TODAY, 'period' => 1, 'status' => 'present', 'method' => AttendanceMethod::Card]);
        app(ChangeTaking::class)->stop([$this->subject->id], [$this->present->id]);
        app(TimetableVersion::class)->bumpRoster();

        $page = $this->get($this->url(self::TODAY))->assertOk()->assertDontSeeText('出席を取る');
        $this->assertEqualsCanonicalizing([$this->present->id, $this->missing->id], $page->viewData('students')->modelKeys());
        $this->assertNull($page->viewData('checkinPeriod'));
    }

    private function url(string $date): string
    {
        return route('teacher.subjects.attendance', [$this->subject, 'date' => $date]);
    }

    private function statusOf(Student $student): AttendanceStatus
    {
        return Attendance::query()->where('student_id', $student->id)->where('date', '2026-12-09')->sole()->status;
    }
}
