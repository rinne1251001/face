<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CalendarDay;
use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\SpecialClass;
use App\Models\Subject;
use Database\Factories\SchoolClassFactory;
use Database\Factories\SubjectFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * スケジュールの登録（Admin\ScheduleController の storeDay・storeSpecialClass・storeLessonChange）
 *   休校・振替・変則授業・クラスの授業変更が、送った値のとおりに保存されるか
 *
 * 2026年度。国語はクラス A の水曜1限・数学はクラス A の水曜2限
 */
class ScheduleActionsTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private SchoolClass $class;

    private Subject $japanese;

    private Subject $math;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->actingAsAdmin();

        $this->class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id]);
        $this->japanese = $this->wednesdaySubject(null, 1, 1);
        $this->math = $this->wednesdaySubject(null, 2, 2);
        $this->japanese->schoolClasses()->attach($this->class->id);
        $this->math->schoolClasses()->attach($this->class->id);
        // どのクラスの授業かは、受講生の在籍で決まる（SubjectClassMap）
        $student = $this->studentOf($this->japanese, $this->class->id);
        $this->math->students()->attach($student->id);
    }

    // 休校（期間）と、振替（1日だけ。ほかの日の時間割で授業をする）
    public function test_days_off_and_a_substitute_day_are_saved(): void
    {
        $this->post(route('admin.schedules.days.store'), [
            'date_mode' => 'range', 'start_date' => '2026-12-24', 'end_date' => '2026-12-26', 'note' => '冬休み',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['2026-12-24', '2026-12-25', '2026-12-26'], $this->days());
        $this->assertSame(['冬休み'], CalendarDay::query()->distinct()->pluck('note')->all());
        $this->assertNull(CalendarDay::query()->value('timetable_date'));

        // 12/19（土）に、その週の水曜（12/16）の時間割で授業をする
        $this->post(route('admin.schedules.days.store'), [
            'date_mode' => 'dates', 'dates' => ['2026-12-19', ''], 'day_of_week' => 3, 'week' => '2026-12-14',
        ])->assertSessionHasNoErrors();
        $substitute = CalendarDay::query()->whereDate('date', '2026-12-19')->sole();
        $this->assertSame('2026-12-16', $substitute->timetable_date?->toDateString());
        $this->assertNull($substitute->note);

        // 2日以上を選んで振替にはできない
        $this->post(route('admin.schedules.days.store'), [
            'date_mode' => 'dates', 'dates' => ['2026-12-20', '2026-12-21'], 'day_of_week' => 3,
        ])->assertSessionHasErrors('day_of_week');
    }

    // 変則授業（授業の年度の中だけ。同じ授業・同じ日なら上書き）
    public function test_special_class_is_saved_inside_the_subjects_year_only(): void
    {
        $values = ['subject_id' => $this->japanese->id, 'date' => '2026-12-19', 'period_start' => 3, 'period_end' => 4, 'note' => '補講'];
        $this->post(route('admin.schedules.special-classes.store'), $values)->assertSessionHasNoErrors();
        $this->post(route('admin.schedules.special-classes.store'), ['period_end' => 5] + $values)->assertSessionHasNoErrors();

        $special = SpecialClass::query()->sole();
        $this->assertSame([3, 5, '補講'], [$special->period_start, $special->period_end, $special->note]);

        $this->post(route('admin.schedules.special-classes.store'), ['date' => '2027-04-05'] + $values)
            ->assertSessionHasErrors('date');
    }

    // クラスの授業変更：別の授業に変える・時限を移す・授業を足す
    public function test_lesson_changes_are_saved(): void
    {
        $other = SubjectFactory::new()->create(['academic_year_id' => $this->year->id]);

        $this->post(route('admin.schedules.lesson-changes.store'), [
            'school_class_id' => $this->class->id, 'type' => 'change', 'date' => '2026-12-16',
            'lesson' => "{$this->japanese->id}:1:1", 'to_subject_id' => $other->id, 'note' => '先生の出張',
        ])->assertSessionHasNoErrors();
        $change = ClassLessonChange::query()->where('type', 'change')->sole();
        $this->assertSame([$this->japanese->id, $other->id, 1, 1, '先生の出張'], [$change->from_subject_id, $change->to_subject_id, $change->period_start, $change->period_end, $change->note]);

        // 移動先の時限の数は、元の授業とそろえる
        $this->post(route('admin.schedules.lesson-changes.store'), [
            'school_class_id' => $this->class->id, 'type' => 'move', 'date' => '2026-12-16',
            'lesson' => "{$this->math->id}:2:2", 'to_date' => '2026-12-18', 'to_period_start' => 4, 'to_period_end' => 5,
        ])->assertSessionHasErrors('to_period_end');

        $this->post(route('admin.schedules.lesson-changes.store'), [
            'school_class_id' => $this->class->id, 'type' => 'move', 'date' => '2026-12-16',
            'lesson' => "{$this->math->id}:2:2", 'to_date' => '2026-12-18', 'to_period_start' => 4, 'to_period_end' => 4,
        ])->assertSessionHasNoErrors();
        $moved = ClassLessonChange::query()->where('type', 'move')->orderBy('id')->get();
        $this->assertCount(2, $moved);
        $this->assertSame(['2026-12-18', 4, 4, $this->math->id], [$moved[1]->date->toDateString(), $moved[1]->period_start, $moved[1]->period_end, $moved[1]->to_subject_id]);

        $this->post(route('admin.schedules.lesson-changes.store'), [
            'school_class_id' => $this->class->id, 'type' => 'add', 'date' => '2026-12-17',
            'to_subject_id' => $other->id, 'to_period_start' => 5, 'to_period_end' => 6,
        ])->assertSessionHasNoErrors();
        $added = ClassLessonChange::query()->where('type', 'add')->sole();
        $this->assertSame([null, $other->id, 5, 6], [$added->from_subject_id, $added->to_subject_id, $added->period_start, $added->period_end]);
    }

    /** @return list<string> */
    private function days(): array
    {
        return CalendarDay::query()->orderBy('date')->get()->map(fn (CalendarDay $day): string => $day->date->toDateString())->values()->all();
    }
}
