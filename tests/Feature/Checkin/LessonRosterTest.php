<?php

declare(strict_types=1);

namespace Tests\Feature\Checkin;

use App\Actions\Roster\OpenedSubjects;
use App\Actions\Roster\SyncStudentSubjects;
use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\LessonRoster;
use Carbon\CarbonImmutable;
use Database\Factories\AcademicYearFactory;
use Database\Factories\EnrollmentFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\StudentFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 「この生徒は、この日のこの時限に、この授業を受けるか」（LessonRoster）
 *   出席一覧の表・先生の受付・受付画面の人数が、同じ判定になっているか
 *
 * 授業：水曜 1〜2限。受けるクラスは 1T1 と 1T2（それぞれ1人）。クラス未定の生徒が1人。休学中の生徒が1人（1T1）
 *       受講生の行はあるが、授業の年度（2026年度）に在籍していない生徒が1人（2025年度だけに在籍。受講生として扱わない）
 * 今日の 1限だけ、1T2 は別の授業に変更（ClassLessonChange）
 */
class LessonRosterTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Teacher $teacher;

    private Subject $subject;

    private Student $inA;        // 1T1

    private Student $inB;        // 1T2（1限は授業変更で受けない）

    private Student $unassigned; // クラス未定

    private Student $onLeave;    // 1T1・今日は休学中

    private Student $outsider;   // 受講生ではない

    private Student $notEnrolled; // 受講生の行はあるが、2026年度に在籍していない

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();

        $this->teacher = TeacherFactory::new()->create();
        $this->subject = $this->wednesdaySubject($this->teacher, 1, 2);
        $classA = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '1T1']);
        $classB = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'name' => '1T2']);
        $this->subject->schoolClasses()->attach([$classA->id, $classB->id]);

        $this->inA = $this->studentOf($this->subject, $classA->id);
        $this->inB = $this->studentOf($this->subject, $classB->id);
        $this->unassigned = $this->studentOf($this->subject);
        $this->onLeave = $this->studentOf($this->subject, $classA->id);
        $this->outsider = StudentFactory::new()->create();
        $this->notEnrolled = StudentFactory::new()->create();
        EnrollmentFactory::new()->create(['student_id' => $this->notEnrolled->id, 'academic_year_id' => AcademicYearFactory::new()->create(['year' => 2025])->id]);
        $this->subject->students()->attach($this->notEnrolled->id);
        StudentLeave::query()->create(['student_id' => $this->onLeave->id, 'type' => 'leave', 'start_date' => '2026-12-01', 'end_date' => null]);

        $this->changeClassToOtherSubject($classB, period: 1);
    }

    public function test_takes_applies_enrollment_leave_and_class_changes(): void
    {
        $roster = app(LessonRoster::class);
        $today = CarbonImmutable::parse(self::TODAY);

        $this->assertTrue($roster->takes($this->inA, $this->subject, $today, 1));
        $this->assertFalse($roster->takes($this->inB, $this->subject, $today, 1));       // 1限は授業変更で受けない
        $this->assertTrue($roster->takes($this->inB, $this->subject, $today, 2));        // 2限は受ける
        $this->assertTrue($roster->takes($this->unassigned, $this->subject, $today, 1)); // クラス未定はいつも受ける
        $this->assertFalse($roster->takes($this->onLeave, $this->subject, $today, 1));   // 休学中
        $this->assertFalse($roster->takes($this->outsider, $this->subject, $today, 1));  // 受講生ではない
        $this->assertFalse($roster->takes($this->notEnrolled, $this->subject, $today, 1)); // 授業の年度に在籍していない
        $this->assertArrayNotHasKey($this->notEnrolled->id, $roster->studentsOn($this->subject, $today));
        $this->assertFalse($roster->takes($this->inA, $this->subject, $today, 3));       // 授業のない時限

        $this->assertSame([$this->onLeave->id], array_keys($roster->awayOn($this->subject, $today)));
        $this->assertSame([$this->onLeave->id], array_keys($roster->awayTakersOn($this->subject, $today, 1)));
    }

    // 受講する授業・クラスを変えたら、キャッシュの期限を待たずに反映する（名簿の版。TimetableVersion::withRoster()）
    public function test_roster_and_class_changes_apply_immediately(): void
    {
        $roster = app(LessonRoster::class);
        $today = CarbonImmutable::parse(self::TODAY);
        $this->assertTrue($roster->takes($this->inA, $this->subject, $today, 1));
        $this->assertFalse($roster->takes($this->inB, $this->subject, $today, 1)); // 1T2 は、1限は受けない

        $this->inB->enrollments()->sole()->update(['school_class_id' => $this->inA->enrollments()->sole()->school_class_id]); // 1T1 へ
        $this->assertTrue($roster->takes($this->inB, $this->subject, $today, 1));

        app(SyncStudentSubjects::class)->handle($this->inA, $this->year, [], null, new OpenedSubjects([$this->subject->id])); // 受講をやめた
        $this->assertFalse($roster->takes($this->inA, $this->subject, $today, 1));
    }

    public function test_attendance_table_checkin_and_head_count_agree(): void
    {
        $this->actingAsTeacher($this->teacher);
        $roster = app(LessonRoster::class);
        $today = CarbonImmutable::parse(self::TODAY);

        // 出席一覧の表：1限に変えてよいセル
        $takes = $this->get(route('teacher.subjects.attendance', $this->subject))->assertOk()->viewData('takes');
        $away = $this->get(route('teacher.subjects.attendance', $this->subject))->viewData('away');

        foreach ([$this->inA, $this->inB, $this->unassigned, $this->onLeave, $this->outsider, $this->notEnrolled] as $student) {
            $expected = $roster->takes($student, $this->subject, $today, 1);
            $this->assertSame($expected, $takes[$student->id][1] ?? false, "表：生徒 {$student->id}");
        }
        $this->assertSame([$this->onLeave->id], $away->pluck('id')->all());

        // 受付画面の人数（1限を受ける生徒）
        $this->get(route('teacher.checkin.show', [$this->subject, 'period' => 1]))->assertOk()->assertViewHas('studentCount', 2);

        // 先生の受付：入校証のみで記録できるのは、1限を受ける生徒だけ（ほかは not_enrolled）
        foreach ([$this->inA, $this->inB, $this->unassigned, $this->onLeave, $this->notEnrolled] as $student) {
            $student->cards()->create(['idm' => strtoupper(substr(md5((string) $student->id), 0, 16)), 'is_active' => true]);
            $result = $this->postJson(route('teacher.checkin.card', $this->subject), [
                'idm' => strtoupper(substr(md5((string) $student->id), 0, 16)),
                'period' => 1,
                'card_only' => true,
                'request_id' => (string) Str::uuid(),
            ])->assertOk()->json('result');

            $expected = $roster->takes($student, $this->subject, $today, 1) ? 'recorded' : 'not_enrolled';
            $this->assertSame($expected, $result, "受付：生徒 {$student->id}");
        }
    }

    public function test_student_not_enrolled_in_subject_year_is_not_shown_or_counted(): void
    {
        $this->actingAsTeacher($this->teacher);

        // 出席一覧の表にも、休学中の一覧にも出ない
        $page = $this->get(route('teacher.subjects.attendance', $this->subject))->assertOk();
        $this->assertFalse($page->viewData('students')->contains('id', $this->notEnrolled->id));
        $this->assertFalse($page->viewData('away')->contains('id', $this->notEnrolled->id));
        $this->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => self::TODAY,
            'before' => json_encode(["{$this->notEnrolled->id}-2" => 'none']),
            'statuses' => [$this->notEnrolled->id => [2 => 'present']],
        ])->assertSessionHasErrors(['statuses' => 'この日の表にない生徒・時限が含まれていたため、反映しませんでした。表が変わっています。確認してから、もう一度反映してください。']);

        // 授業の詳細・一覧・分析の受講生徒数（在籍している4人。休学中の生徒は受講生には数える）
        $this->get(route('teacher.subjects.show', $this->subject))->assertOk()->assertViewHas('studentsCount', 4);
        $listed = $this->get(route('teacher.subjects.index'))->assertOk()->viewData('subjects')->firstWhere('id', $this->subject->id);
        $this->assertSame(4, $listed->students_count);
        $this->assertFalse($this->get(route('teacher.analyses.subject', $this->subject))->assertOk()->viewData('students')->contains('id', $this->notEnrolled->id));
        $this->get(route('teacher.subjects.index', ['students' => '1-20']))->assertOk()->assertSee($this->subject->name);

        // ホームの「今日の授業」の「出席 / 受講生」（在籍している生徒のうち、今日休学中でない3人）
        $today = $this->get(route('teacher.dashboard'))->assertOk()->viewData('subjects')->firstWhere('id', $this->subject->id);
        $this->assertSame(3, $today->students_count);
    }

    public function test_table_does_not_allow_changing_cell_of_student_who_does_not_take_period(): void
    {
        $this->actingAsTeacher($this->teacher);

        // 1T2 の生徒の 1限（授業変更で受けない）は変えられない
        $this->put(route('teacher.subjects.attendance.update', $this->subject), [
            'date' => self::TODAY,
            'before' => json_encode(["{$this->inB->id}-1" => 'none']),
            'statuses' => [$this->inB->id => [1 => 'present']],
        ])->assertSessionHasErrors(['statuses' => 'この日の表にない生徒・時限が含まれていたため、反映しませんでした。表が変わっています。確認してから、もう一度反映してください。']);
    }

    // このクラスは、この時限に別の授業をする（今日だけ）
    private function changeClassToOtherSubject(SchoolClass $class, int $period): void
    {
        $other = $this->wednesdaySubject();
        ClassLessonChange::query()->create([
            'group_id' => (string) Str::uuid(),
            'type' => 'change',
            'school_class_id' => $class->id,
            'date' => self::TODAY,
            'period_start' => $period,
            'period_end' => $period,
            'from_subject_id' => $this->subject->id,
            'to_subject_id' => $other->id,
        ]);
    }
}
