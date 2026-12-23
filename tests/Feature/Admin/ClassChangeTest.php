<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\AttendanceStats;
use App\Services\LessonRoster;
use App\Services\PastClass;
use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Database\Factories\AttendanceFactory;
use Database\Factories\SchoolClassFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 年度の途中でクラスを替えた生徒の、過去の日の出欠は、その日のクラスで判定する（ChangeClass・PastClass）
 *   国語（水曜1限）を 1組と2組が受ける。11/11 と 12/9 は、1組だけ休講（2組の生徒の記録だけがある）。11/18・12/2 は両方が出席
 *   2026-12-16（水）に、1組の $moved を2組に替える
 */
class ClassChangeTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private const CANCELLED = ['2026-11-11', '2026-12-09'];

    private const HELD = ['2026-11-18', '2026-12-02'];

    private Teacher $teacher;

    private Subject $subject;

    private SchoolClass $first;

    private SchoolClass $second;

    private Student $moved;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool('17:00:00');
        $this->teacher = $this->actingAsTeacher();
        $this->actingAsAdmin();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->first = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '1組']);
        $this->second = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '2組']);
        $this->first->teachers()->attach($this->teacher->id);
        $this->second->teachers()->attach($this->teacher->id);
        $this->moved = $this->studentOf($this->subject, $this->first->id);
        $classmate = $this->studentOf($this->subject, $this->first->id);
        $other = $this->studentOf($this->subject, $this->second->id);
        foreach (self::CANCELLED as $day) {
            ClassLessonChange::query()->create(['group_id' => (string) Str::uuid(), 'type' => 'cancel', 'school_class_id' => $this->first->id, 'date' => $day, 'period_start' => 1, 'period_end' => 1, 'from_subject_id' => $this->subject->id]);
            $this->attend($other, $day);
        }
        foreach (self::HELD as $day) {
            foreach ([$this->moved, $classmate, $other] as $student) {
                $this->attend($student, $day);
            }
        }
    }

    // クラスを替えても、替える前の休講の日は欠席にならず、前の担任の過去の表にも残る
    public function test_past_days_are_judged_by_the_class_of_that_day(): void
    {
        $this->assertSame(['present' => 2, 'absent' => 0], $this->counts());

        $this->move($this->second)->assertSessionHasNoErrors();

        $this->assertSame([[$this->first->id, TakingPeriod::FROM_START, '2026-12-15']], $this->past());
        $this->assertSame(['present' => 2, 'absent' => 0], $this->counts());

        // 担任の表：替える前の日は1組、替えた日からは2組
        foreach (['2026-12-02' => $this->first, self::TODAY => $this->second] as $day => $class) {
            foreach ([$this->first, $this->second] as $table) {
                $page = $this->get(route('teacher.classes.show', [$table, 'date' => $day]))->assertOk();
                $this->assertSame($table->is($class), isset($page->viewData('cells')["{$this->moved->id}-{$this->subject->id}-1"]), "{$day} {$table->name}");
            }
        }
        // 前の担任は、替える前の日の出欠を直せる
        $this->put(route('teacher.classes.attendance.update', $this->first), [
            'date' => '2026-12-02', 'before' => json_encode(["{$this->moved->id}-{$this->subject->id}-1" => 'present']), 'statuses' => [$this->moved->id => [$this->subject->id => [1 => 'late']]],
        ])->assertSessionHas('status', '出欠を1件変更しました。');

        // 担当授業の出席一覧：その日のクラスで、受けるか・クラス名を決める
        $roster = app(LessonRoster::class);
        $this->assertFalse($roster->takes($this->moved, $this->subject, CarbonImmutable::parse('2026-12-09'), 1));
        $this->assertTrue($roster->takes($this->moved, $this->subject, CarbonImmutable::parse(self::TODAY), 1));
        $this->assertSame(['1組', '2組'], [$this->classNameOn('2026-12-02'), $this->classNameOn(self::TODAY)]);
    }

    // 終わった月の集計を取ってあっても、クラスを替えた日を直したら数え直す
    public function test_dates_can_be_given_and_corrected(): void
    {
        $this->counts(); // 11月の集計を取っておく

        // 11/1 から2組だった：11/11・12/9 は2組の授業があったので欠席
        $this->move($this->second, '2026-11-01')->assertSessionHasNoErrors();
        $this->assertSame([[$this->first->id, TakingPeriod::FROM_START, '2026-10-31']], $this->past());
        $this->assertSame(['present' => 2, 'absent' => 2], $this->counts());

        // クラスはそのままで、日付だけを直す：12/1 から（11/11 は1組なので休講）
        $this->move($this->second, '2026-12-01')->assertSessionHasNoErrors();
        $this->assertSame([[$this->first->id, TakingPeriod::FROM_START, '2026-11-30']], $this->past());
        $this->assertSame(['present' => 2, 'absent' => 1], $this->counts());

        // 出席番号だけを変えた保存では、変わらない
        $this->move($this->second, '2026-12-01', '7')->assertSessionHasNoErrors();
        $this->assertSame([[$this->first->id, TakingPeriod::FROM_START, '2026-11-30']], $this->past());

        // 空：はじめから2組だった（入力の間違い）
        $this->move($this->second, '')->assertSessionHasNoErrors();
        $this->assertSame([], $this->past());
        $this->assertSame(['present' => 2, 'absent' => 2], $this->counts());
    }

    // 何度も替えた・すぐに戻した・未定にした
    public function test_periods_stay_in_order(): void
    {
        $third = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '3組']);
        $this->move($this->second);
        $this->move($this->first); // 同じ日に戻した
        $this->assertSame([], $this->past());

        $this->move($this->second, '2026-10-01');
        $this->move($third, '2026-12-01');
        $this->assertSame([[$this->first->id, TakingPeriod::FROM_START, '2026-09-30'], [$this->second->id, '2026-10-01', '2026-11-30']], $this->past());
        $this->move($this->first, '2026-11-01'); // 前の期間の途中から
        $this->assertSame([[$this->first->id, TakingPeriod::FROM_START, '2026-09-30'], [$this->second->id, '2026-10-01', '2026-10-31']], $this->past());

        $this->move(null); // 未定にしても、いた間のクラスは残る
        $this->assertSame([$this->first->id, '2026-11-01', '2026-12-15'], $this->past()[2]);
        $this->assertArrayNotHasKey($this->moved->id, PastClass::membersOn($this->first, self::TODAY));
        $this->assertArrayHasKey($this->moved->id, PastClass::membersOn($this->first, '2026-12-15'));
        $this->move($this->second); // 未定からクラスが決まっただけなら、期間は増えない
        $this->assertCount(3, $this->past());
    }

    // まだ出欠を取り始めていないとき・年度の外の日付
    public function test_no_history_before_lessons_start_and_dates_are_checked(): void
    {
        $fresh = $this->studentOf($this->wednesdaySubject(), $this->first->id);
        $this->move($this->second, student: $fresh)->assertSessionHasNoErrors();
        $this->assertSame([], $this->past($fresh));

        foreach (['2026-03-31', '2026-12-17', 'きのう'] as $day) {
            $this->move($this->second, $day)->assertSessionHasErrors('class_since');
        }
        $this->assertSame($this->first->id, $this->moved->enrollments()->sole()->school_class_id);
    }

    // 編集画面：前のクラスと、替えた日が出る。前にいた生徒がいるクラスは削除できない
    public function test_edit_screen_shows_the_history_and_the_class_cannot_be_deleted(): void
    {
        $edit = fn (): TestResponse => $this->get(route('admin.students.edit', [$this->moved, 'year' => 2026]))->assertOk();
        $this->assertSame(['past' => [], 'since' => '', 'default' => self::TODAY, 'min' => '2026-04-01', 'max' => self::TODAY], $edit()->viewData('classHistory'));

        $this->move($this->second);
        $edit()->assertSeeText('前のクラス：1組（2026/12/15まで）')->assertSee('data-since="'.self::TODAY.'"', false);

        $this->first->enrollments()->update(['school_class_id' => $this->second->id]); // 1組の生徒をいなくする
        $this->from(route('admin.classes.index'))->delete(route('admin.classes.destroy', $this->first))->assertSessionHas('error', '「1組」には、年度の途中までこのクラスだった生徒がいるため削除できません。');
        $this->assertModelExists($this->first);
    }

    private function attend(Student $student, string $day): void
    {
        AttendanceFactory::new()->create(['student_id' => $student->id, 'subject_id' => $this->subject->id, 'date' => $day, 'period' => 1, 'status' => 'present']);
    }

    // 生徒の画面で、クラスを替えて保存する（$since が null なら、日付の欄を送らない）
    private function move(?SchoolClass $class, ?string $since = null, ?string $number = null, ?Student $student = null): TestResponse
    {
        $student ??= $this->moved;
        $subjects = $student->subjects()->pluck('subjects.id')->all();

        return $this->put(route('admin.students.update', [$student, 'year' => 2026]), [
            'name' => $student->name, 'furigana' => 'セイト', 'student_number' => $student->student_number, 'is_active' => '1',
            'department_id' => $student->enrollments()->sole()->department_id, 'grade' => 1, 'school_class_id' => $class?->id, 'attend_number' => $number,
            'subject_ids' => $subjects, 'subjects_before' => json_encode(['ids' => $subjects]),
        ] + ($since === null ? [] : ['class_since' => $since]));
    }

    /** @return list<array{0: int, 1: string, 2: string}> */
    private function past(?Student $student = null): array
    {
        $id = ($student ?? $this->moved)->id;

        return PastClass::ofStudents([$id], $this->year->id)[$id] ?? [];
    }

    /** @return array{present: int, absent: int} */
    private function counts(): array
    {
        $this->app->forgetInstance(AttendanceStats::class);
        $summary = AttendanceStats::summarize($this->app->make(AttendanceStats::class)->forStudent($this->moved->fresh() ?? $this->moved, $this->year));

        return ['present' => $summary['present'], 'absent' => $summary['absent']];
    }

    private function classNameOn(string $day): ?string
    {
        $students = $this->get(route('teacher.subjects.attendance', [$this->subject, 'date' => $day]))->assertOk()->viewData('students');

        return $students->firstWhere('id', $this->moved->id)?->enrollmentFor($this->year)?->schoolClass?->name;
    }
}
