<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\Teacher;
use App\Services\AttendanceStats;
use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Database\Factories\AttendanceFactory;
use Database\Factories\ClassroomFactory;
use Database\Factories\SchoolClassFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 年度の途中で時間割（曜日・時限）を変えても、過去の日は、その日の時間割で判定する（ChangeTimetable・Subject::scheduleOn()）
 *   国語（水曜1限）を 1組と2組が受ける。11/11 と 12/9 は、1組だけ休講（2組の生徒の記録だけがある）。11/18・12/2 は両方が出席
 *   2026-12-16（水）17:00 に、木曜2限に変える
 */
class TimetableChangeTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private const THURSDAY = 4;

    private Teacher $teacher;

    private Subject $subject;

    private SchoolClass $first;

    private Student $student;

    private Student $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('17:00:00');
        $this->teacher = $this->actingAsTeacher();
        $this->actingAsAdmin();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->first = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '1組']);
        $this->first->teachers()->attach($this->teacher->id);
        $second = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '2組']);
        $this->student = $this->studentOf($this->subject, $this->first->id);
        $this->other = $this->studentOf($this->subject, $second->id);
        foreach (['2026-11-11', '2026-12-09'] as $day) {
            ClassLessonChange::query()->create(['group_id' => (string) Str::uuid(), 'type' => 'cancel', 'school_class_id' => $this->first->id, 'date' => $day, 'period_start' => 1, 'period_end' => 1, 'from_subject_id' => $this->subject->id]);
            $this->attend($this->other, $day);
        }
        foreach (['2026-11-18', '2026-12-02'] as $day) {
            $this->attend($this->student, $day);
            $this->attend($this->other, $day);
        }
    }

    // 出席率・これまでの出席・登校時間は、変える前と同じ。これからの日は、新しい時間割
    public function test_past_days_keep_the_old_timetable(): void
    {
        [$counts, $days, $arrivals] = [$this->counts(), $this->lessonDays(), $this->arrivals()];
        $this->assertSame(['present' => 2, 'absent' => 0], $counts);

        $this->change([self::THURSDAY => 2])->assertSessionHasNoErrors();

        $this->assertSame([['水曜 1限', TakingPeriod::FROM_START, '2026-12-15'], ['木曜 2限', self::TODAY, TakingPeriod::NO_END]], $this->rows());
        $this->assertSame($counts, $this->counts());
        $this->assertSame(array_values(array_diff($days, [self::TODAY])), $this->lessonDays()); // 今日は、もう新しい時間割（水曜の授業はない）
        $this->assertSame(array_values(array_diff($arrivals, ['2026-12-16:1'])), $this->arrivals());

        $subject = $this->subject->fresh();
        $this->assertSame([[1], [2], []], array_map(fn (string $day): array => $subject->periodsOn(CarbonImmutable::parse($day)), ['2026-12-02', '2026-12-17', '2026-12-23']));
        $this->assertSame('木曜 2限', $subject->schedule_label);
        $this->get(route('admin.subjects.show', $subject))->assertOk()->assertSeeText('前の時間割：水曜 1限（2026/12/15まで）');
        // 担任の表・担当授業の出席一覧も、その日の時間割
        $this->get(route('teacher.classes.show', [$this->first, 'date' => '2026-11-25']))->assertOk()->assertViewHas('cells', fn (array $cells): bool => $cells !== []);
        $this->get(route('teacher.subjects.attendance', [$subject, 'date' => '2026-12-02']))->assertOk()->assertViewHas('offTimetable', []);
    }

    /** @return array<string, array{0: string|null, 1: string}> */
    public static function defaults(): array
    {
        return [
            '今日の出欠を取っている … 明日から' => [self::TODAY, '2026-12-17'],
            'きのうまでに取っている … 今日から' => ['2026-12-15', self::TODAY],
            'まだ取っていない … 年度の最初から' => [null, ''],
        ];
    }

    // 日付を決めないで変えたとき、いつから変わるか（編集画面の初期値も同じ）
    #[DataProvider('defaults')]
    public function test_default_day(?string $attended, string $expected): void
    {
        $subject = $this->wednesdaySubject($this->teacher);
        $student = $this->studentOf($subject);
        if ($attended !== null) {
            $this->attend($student, $attended, $subject);
        }

        $history = $this->get(route('admin.subjects.edit', $subject))->assertOk()->viewData('timetableHistory');
        $this->assertSame(['past' => [], 'since' => '', 'default' => $expected, 'min' => '2026-04-01', 'max' => '2026-12-17', 'slots' => [3 => '1-1']], $history);

        $this->change([self::THURSDAY => 2], subject: $subject)->assertSessionHasNoErrors();
        $this->assertSame($expected ?: TakingPeriod::FROM_START, $this->rows($subject)[$attended === null ? 0 : 1][1]);
        $this->assertCount($attended === null ? 1 : 2, $this->rows($subject));
    }

    // 日付を決めて変える・あとから日付だけを直す・もとの時間割に戻す
    public function test_dates_can_be_given_and_corrected(): void
    {
        $this->change([self::THURSDAY => 2], '2026-12-01');
        $this->assertSame([['水曜 1限', TakingPeriod::FROM_START, '2026-11-30'], ['木曜 2限', '2026-12-01', TakingPeriod::NO_END]], $this->rows());

        foreach (['2026-12-10' => '2026-12-09', '2026-11-01' => '2026-10-31'] as $since => $until) { // 後ろへ・前へ
            $this->change([self::THURSDAY => 2], $since)->assertSessionHasNoErrors();
            $this->assertSame([['水曜 1限', TakingPeriod::FROM_START, $until], ['木曜 2限', $since, TakingPeriod::NO_END]], $this->rows());
        }

        $this->change([self::THURSDAY => 2]); // 日付の欄を送らない（ほかの項目だけを変えた）なら、そのまま
        $this->assertSame('2026-11-01', $this->rows()[1][1]);

        $this->change([self::WEDNESDAY => 1], '2026-11-01'); // まちがえて変えて、同じ日から戻した
        $this->assertSame([['水曜 1限', TakingPeriod::FROM_START, TakingPeriod::NO_END]], $this->rows());

        // 3つの時間割：真ん中の期間の途中から変えると、そのあとの時間割は使わないことになる
        $this->change([self::THURSDAY => 2], '2026-10-01');
        $this->change([5 => 3], '2026-12-01');
        $this->change([self::WEDNESDAY => 4], '2026-11-01');
        $this->assertSame([['水曜 1限', TakingPeriod::FROM_START, '2026-09-30'], ['木曜 2限', '2026-10-01', '2026-10-31'], ['水曜 4限', '2026-11-01', TakingPeriod::NO_END]], $this->rows());
    }

    // 空の日付：年度の最初からこの時間割だった（入力の間違い）。時間割にないコマになっても、休講だったクラスは欠席に数えない
    public function test_empty_date_rewrites_the_whole_year(): void
    {
        $this->change([self::THURSDAY => 2], '')->assertSessionHasNoErrors();

        $this->assertSame([['木曜 2限', TakingPeriod::FROM_START, TakingPeriod::NO_END]], $this->rows());
        $this->assertSame(['present' => 2, 'absent' => 0], $this->counts());
    }

    // 毎週の授業をなくしても、それまでの日は残る。また作れば、その日から
    public function test_all_days_can_be_removed(): void
    {
        $this->change([], '2026-12-10');
        $this->assertSame([['水曜 1限', TakingPeriod::FROM_START, '2026-12-09']], $this->rows());
        $this->assertSame(['present' => 2, 'absent' => 0], $this->counts());
        $this->assertSame('2026-12-10', $this->get(route('admin.subjects.edit', $this->subject))->viewData('timetableHistory')['since']);

        $this->change([5 => 1], self::TODAY);
        $this->assertSame([['水曜 1限', TakingPeriod::FROM_START, '2026-12-09'], ['金曜 1限', self::TODAY, TakingPeriod::NO_END]], $this->rows());
    }

    // 教室・担当教師だけを変えたときは、期間を分けない。前の時間割の教室は、クラスや教師の画面から保存しても残る
    public function test_rooms_do_not_split_the_period_and_past_rooms_are_kept(): void
    {
        [$old, $new] = [ClassroomFactory::new()->create(), ClassroomFactory::new()->create()];
        $this->change([self::WEDNESDAY => 1], room: $old->id);
        $this->assertCount(1, $this->rows());

        $this->change([self::THURSDAY => 2], room: $new->id);
        $this->assertSame([$new->id], $this->get(route('teacher.subjects.index'))->assertOk()->viewData('classrooms')->modelKeys()); // 担当授業の一覧の教室は、いまの時間割だけ
        $this->put(route('admin.teachers.update', $this->teacher), ['name' => $this->teacher->name, 'login_id' => $this->teacher->login_id, 'can_login' => '1', 'year' => 2026])->assertSessionHasNoErrors();

        [$past, $current] = SubjectSchedule::query()->where('subject_id', $this->subject->id)->orderBy('starts_on')->with('rooms')->get()->all();
        $this->assertSame([[$old->id, $this->teacher->id], [$new->id, null]], array_map(
            static fn (SubjectSchedule $row): array => [$row->rooms->sole()->classroom_id, $row->rooms->sole()->teacher_id], [$past, $current],
        ));
    }

    public function test_dates_outside_the_year_or_after_tomorrow_are_refused(): void
    {
        foreach (['2026-03-31', '2026-12-18', 'きのう'] as $day) {
            $this->change([self::THURSDAY => 2], $day)->assertSessionHasErrors('schedule_since');
        }
        $this->assertCount(1, $this->rows());
        $this->change([self::THURSDAY => 2], '2026-12-17')->assertSessionHasNoErrors();
        $this->assertSame([1], $this->subject->fresh()->periodsOn(CarbonImmutable::parse(self::TODAY))); // 今日までは、前の時間割
    }

    private function attend(Student $student, string $day, ?Subject $subject = null): void
    {
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => ($subject ?? $this->subject)->id, 'date' => $day, 'period' => 1, 'status' => 'present', 'checked_at' => "{$day} 08:35:00"]);
    }

    /**
     * 授業の画面で、時間割を変えて保存する（$since が null なら、日付の欄を送らない）
     *
     * @param  array<int, int>  $days  曜日 => 時限
     */
    private function change(array $days, ?string $since = null, ?int $room = null, ?Subject $subject = null): TestResponse
    {
        $subject ??= $this->subject;
        $ids = $subject->students()->pluck('students.id')->all();
        $rooms = $room === null ? [] : [['classroom_id' => $room, 'teacher_id' => $this->teacher->id]];

        return $this->put(route('admin.subjects.update', $subject), [
            'name' => $subject->name, 'grade' => 1, 'days' => array_keys($days), 'teacher_ids' => [$this->teacher->id], 'class_ids' => [], 'rooms_by_class' => '0',
            'schedules' => array_map(static fn (int $period): array => ['period_start' => $period, 'period_end' => $period, 'rooms' => $rooms], $days),
            'students_listed' => '1', 'student_ids' => $ids, 'students_before' => json_encode($ids), 'schedules_before' => '{}', 'form_end' => '1',
        ] + ($since === null ? [] : ['schedule_since' => $since]));
    }

    /** @return list<array{0: string, 1: string, 2: string}> [曜日と時限, 初日, 最後の日]（古い順） */
    private function rows(?Subject $subject = null): array
    {
        return array_values(SubjectSchedule::query()->where('subject_id', ($subject ?? $this->subject)->id)->orderBy('starts_on')->get()
            ->map(static fn (SubjectSchedule $row): array => [$row->label, ...TakingPeriod::of($row)])->all());
    }

    /** @return array{present: int, absent: int} 1組の生徒の、出席と欠席 */
    private function counts(): array
    {
        $this->app->forgetScopedInstances();
        $counts = AttendanceStats::summarize(app(AttendanceStats::class)->forSubject($this->subject->fresh())->where('student_id', $this->student->id));

        return ['present' => $counts['present'], 'absent' => $counts['absent']];
    }

    /** @return list<string> */
    private function lessonDays(): array
    {
        $this->app->forgetScopedInstances();

        return app(AttendanceStats::class)->history()->lessonDays($this->subject->fresh());
    }

    /** @return list<string> 登校時間の画面の「日付:開始時限」 */
    private function arrivals(): array
    {
        $months = $this->get(route('teacher.analyses.student', $this->student))->assertOk()->viewData('arrivals');

        return array_values(array_map(static fn (array $row): string => $row['date']->toDateString().':'.$row['period'], array_merge(...array_values($months))));
    }
}
