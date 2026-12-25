<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Actions\Roster\ChangeTaking;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\AttendanceHistory;
use App\Services\AttendanceStats;
use App\Services\TimetableVersion;
use Carbon\CarbonImmutable;
use Database\Factories\AttendanceFactory;
use Database\Factories\SchoolClassFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 担任のクラスの表：いまの時間割・受講生になくても、出欠の記録があるコマは、見ることも直すこともできる
 *   水曜1限だった授業（1組と2組が受ける）を、12/16（水）に木曜2限へ変えた。先生は1組の担任
 *   12/2（水）1限 … 2組の生徒だけが出席（1組は全員欠席） ／ 12/9（水）1限 … 1組の $present が出席
 */
class PastClassTableTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Teacher $teacher;

    private SchoolClass $class;

    private SchoolClass $otherClass;

    private Subject $subject;

    private Student $present;

    private Student $missing;

    private Student $neighbor; // 2組の生徒

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('17:00:00');
        $this->teacher = $this->actingAsTeacher();
        [$this->class, $this->otherClass] = [
            SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]),
            SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]),
        ];
        $this->class->teachers()->attach($this->teacher->id);
        $this->subject = $this->wednesdaySubject();
        $this->class->subjects()->attach($this->subject->id);
        [$this->present, $this->missing, $this->neighbor] = [
            $this->studentOf($this->subject, $this->class->id),
            $this->studentOf($this->subject, $this->class->id),
            $this->studentOf($this->subject, $this->otherClass->id),
        ];
        $this->attend($this->neighbor, '2026-12-02');
        $this->attend($this->present, '2026-12-09');
    }

    public function test_past_records_are_shown_and_edited_after_the_timetable_changed(): void
    {
        $before = $this->shown($this->page('2026-12-09')->assertDontSeeText('いまの時間割にはありませんが'));
        $this->moveToThursday();

        // 曜日を変えたあとも、同じ表が出る（記録がない生徒は、受付が終わったコマなので「欠席（記録なし）」）
        $page = $this->page('2026-12-09')->assertSeeText("※ {$this->subject->name} 1限は、いまの時間割にはありませんが、出欠の記録があるため表示しています。");
        $this->assertSame([$this->cell($this->present) => 'present', $this->cell($this->missing) => AttendanceStatus::UNRECORDED], $before);
        $this->assertSame($before, $this->shown($page));
        $this->assertSame(["{$this->subject->id}-1"], $page->viewData('closedLessons'));

        $this->update('2026-12-09', $before, [$this->present->id => 'late', $this->missing->id => 'excused'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', '出欠を2件変更しました。');
        $this->assertSame(
            [$this->present->id => AttendanceStatus::Late, $this->missing->id => AttendanceStatus::Excused],
            Attendance::query()->where('date', '2026-12-09')->orderBy('student_id')->pluck('status', 'student_id')->all(),
        );
    }

    // ほかのクラスの記録だけがある日（このクラスは全員欠席）も、行われた授業なので出す
    public function test_a_day_recorded_only_by_another_class_is_shown(): void
    {
        $this->moveToThursday();

        $page = $this->page('2026-12-02')->assertSeeText('欠席（記録なし）');
        $this->assertSame([$this->cell($this->present) => 'none', $this->cell($this->missing) => 'none'], $this->shown($page));
    }

    // 分析のクラスの「これまでの出席」：欠席に数えている日は、ほかのクラスの記録だけがある日も出す（担任の表と同じ）
    public function test_class_analysis_shows_every_day_counted_as_absent(): void
    {
        $this->moveToThursday();
        $stats = app(AttendanceStats::class);

        $this->assertSame(['present' => 1, 'absent' => 3], array_intersect_key(AttendanceStats::summarize($stats->forClass($this->class)), ['present' => 0, 'absent' => 0]));
        $days = $stats->history()->classLessonDays($this->class, CarbonImmutable::parse('2026-11-30'), CarbonImmutable::parse('2026-12-09'));
        $this->assertSame(['2026-12-09', '2026-12-03', '2026-12-02'], $days); // 12/3 は、いまの時間割（木曜）の授業の日
        $history = $stats->history()->classLessonCells($this->class, ['2026-12-02', '2026-12-09']);
        $this->assertSame([[1], [1]], array_column($history['days'], 'periods'));
        $this->assertSame([
            $this->present->id => ['2026-12-02|1' => AttendanceHistory::CELL_MISSING, '2026-12-09|1' => 'present'],
            $this->missing->id => ['2026-12-02|1' => AttendanceHistory::CELL_MISSING, '2026-12-09|1' => AttendanceHistory::CELL_MISSING],
        ], $history['cells']);

        // このクラスだけ休講だった日は、欠席に数えないので、出さない
        ClassLessonChange::query()->create(['group_id' => (string) Str::uuid(), 'type' => 'cancel', 'school_class_id' => $this->class->id, 'date' => '2026-12-03', 'period_start' => 2, 'period_end' => 2, 'from_subject_id' => $this->subject->id]);
        AttendanceFactory::new()->create(['student_id' => $this->neighbor->id, 'subject_id' => $this->subject->id, 'date' => '2026-12-03', 'period' => 2, 'status' => 'present']);
        $this->app->forgetInstance(AttendanceStats::class);
        $this->assertSame([], app(AttendanceStats::class)->history()->classLessonDays($this->class, CarbonImmutable::parse('2026-12-03'), CarbonImmutable::parse('2026-12-03')));
        $this->get(route('teacher.analyses.class', [$this->class, 'date' => '2026-12-02', 'tab' => 'history']))->assertOk();
    }

    // 記録がない日は、これまでどおり「授業はありません」。セルを送っても、反映しない
    public function test_days_without_records_follow_the_timetable(): void
    {
        $this->moveToThursday();

        $this->page('2026-11-25')->assertSeeText('このクラスの生徒が受講する授業はありません');
        $this->update('2026-11-25', [$this->cell($this->present) => 'none'], [$this->present->id => 'present'])->assertSessionHasErrors('statuses');

        $this->assertSame([$this->cell($this->present, period: 2), $this->cell($this->missing, period: 2)], array_keys($this->shown($this->page('2026-12-10')))); // 木曜2限（いまの時間割）
    }

    // クラスの授業変更で、このクラスだけ休講にしたコマ：ほかのクラスの記録があっても出さない。このクラスの生徒の記録があれば、その生徒の分だけ出す
    public function test_a_lesson_cancelled_for_this_class_shows_only_its_own_records(): void
    {
        foreach (['2026-12-02', '2026-12-09'] as $day) {
            ClassLessonChange::query()->create([
                'group_id' => (string) Str::uuid(), 'type' => 'cancel', 'school_class_id' => $this->class->id, 'date' => $day,
                'period_start' => 1, 'period_end' => 1, 'from_subject_id' => $this->subject->id,
            ]);
        }

        $this->page('2026-12-02')->assertSeeText('このクラスの生徒が受講する授業はありません');
        $this->assertSame([$this->cell($this->present) => 'present'], $this->shown($this->page('2026-12-09')));
        $this->update('2026-12-09', [$this->cell($this->missing) => 'none'], [$this->missing->id => 'present'])->assertSessionHasErrors('statuses');
    }

    // 受講をやめた・登録の間違いとして外した生徒：記録があるコマだけは残る
    public function test_records_of_students_no_longer_taking_the_subject_stay(): void
    {
        $this->attend($this->present, self::TODAY);
        app(ChangeTaking::class)->stop([$this->subject->id], [$this->present->id]);
        app(TimetableVersion::class)->bumpRoster();
        $this->assertSame([$this->cell($this->present) => 'present', $this->cell($this->missing) => 'none'], $this->shown($this->page(self::TODAY)));

        // 1組のだれも受けていないことにしても（受講の記録がなくなる）、記録は見て直せる
        app(ChangeTaking::class)->stop([$this->subject->id], [$this->present->id, $this->missing->id], never: true);
        app(TimetableVersion::class)->bumpRoster();
        $shown = $this->shown($this->page('2026-12-09'));
        $this->assertSame([$this->cell($this->present) => 'present'], $shown);
        $this->update('2026-12-09', $shown, [$this->present->id => 'absent'])->assertSessionHasNoErrors()->assertSessionHas('status', '出欠を1件変更しました。');
        $this->page('2026-12-02')->assertSeeText('このクラスの生徒が受講する授業はありません');
    }

    // 休学中の生徒は、記録があっても表に出さない（これまでどおり）
    public function test_students_on_leave_are_not_shown(): void
    {
        $this->moveToThursday();
        StudentLeave::query()->create(['student_id' => $this->present->id, 'type' => 'leave', 'start_date' => '2026-12-01', 'end_date' => null]);

        $this->assertSame([$this->cell($this->missing) => 'none'], $this->shown($this->page('2026-12-02')));
        $this->page('2026-12-09')->assertDontSee("statuses[{$this->present->id}]", false);
    }

    private function moveToThursday(): void
    {
        $this->subject->schedules()->update(['day_of_week' => 4, 'period_start' => 2, 'period_end' => 2]);
        app(TimetableVersion::class)->bump();
    }

    private function attend(Student $student, string $date): void
    {
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => $this->subject->id, 'date' => $date, 'period' => 1, 'status' => 'present']);
    }

    private function cell(Student $student, int $period = 1): string
    {
        return "{$student->id}-{$this->subject->id}-{$period}";
    }

    private function page(string $date): TestResponse
    {
        return $this->get(route('teacher.classes.show', [$this->class, 'date' => $date]))->assertOk();
    }

    /**
     * @param  array<string, string>  $before
     * @param  array<int, string>  $statuses  生徒ID => 1限の出欠
     */
    private function update(string $date, array $before, array $statuses): TestResponse
    {
        return $this->put(route('teacher.classes.attendance.update', $this->class), [
            'date' => $date,
            'before' => json_encode($before),
            'statuses' => array_map(fn (string $status): array => [$this->subject->id => [1 => $status]], $statuses),
        ]);
    }

    /** @return array<string, string> 表に出ているセル（「生徒ID-授業ID-時限」 => 出欠） */
    private function shown(TestResponse $page): array
    {
        $this->assertSame(1, preg_match('/name="before"[^>]*value="([^"]*)"/', (string) $page->getContent(), $m));

        return (array) json_decode(html_entity_decode($m[1]), true, flags: JSON_THROW_ON_ERROR);
    }
}
