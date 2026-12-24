<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Database\Factories\AcademicYearFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\EnrollmentFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\StudentFactory;
use Database\Factories\SubjectFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 生徒の分析の「現時点で推移が似ている卒業生・退学生」（SimilarLeavers）
 *   今日は 2026-12-16。毎月10コマの授業があり、月ごとの欠席の数で推移を作る（4月〜11月。12月はまだ記録がない）
 */
class SimilarLeaversTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private const MONTHS = [4, 5, 6, 7, 9, 10, 11, 12, 1, 2]; // 8月・3月は授業なし

    private const SLIPPING = [0, 1, 1, 2, 3, 4, 5]; // 4月〜11月の、10コマのうちの欠席の数

    private Teacher $teacher;

    private Department $department;

    private SchoolClass $class;

    private Student $student;

    /** @var array<int, Subject> 年度 => 授業 */
    private array $subjects = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSchool();
        $this->teacher = $this->actingAsTeacher();
        $this->department = DepartmentFactory::new()->create(['name' => '情報処理科', 'years' => 2]);
        $this->class = SchoolClassFactory::new()->create(['academic_year_id' => $this->year->id, 'grade' => 1]);
        $this->class->teachers()->attach($this->teacher->id);

        $this->student = StudentFactory::new()->create();
        $this->enroll($this->student, 2026, 1, null, $this->class->id);
        $this->attendYear($this->student, 2026, self::SLIPPING);
    }

    public function test_shows_the_closest_leavers_without_names(): void
    {
        // 似ている順：卒業（差0）→ 退学（差10以内）。ほかの2人は、推移が違う・まだ在籍している
        $graduate = $this->leaver([[2024, 1, 'promoted'], [2025, 2, 'graduated']], [2024 => [...self::SLIPPING, 6, 7, 8]]);
        $dropout = $this->leaver([[2024, 1, 'repeated'], [2025, 1, 'withdrawn']], [2025 => [0, 1, 2, 2, 4, 4, 5, 9, 10, 10]]);
        $this->leaver([[2024, 1, 'promoted'], [2025, 2, 'graduated']], [2024 => [9, 9, 9, 9, 9, 9, 9, 9, 9, 9]]);
        $this->leaver([[2025, 1, 'promoted'], [2026, 2, null]], [2025 => [...self::SLIPPING, 5, 5, 5]]);

        $response = $this->page();
        $similar = $response->viewData('similar');
        $this->assertTrue($similar['complete']);
        $this->assertSame(
            [
                ['entered' => 2024, 'left' => 2025, 'result' => 'graduated', 'label' => '卒業', 'years' => 2, 'department' => '情報処理科', 'year' => 2024, 'grade' => 1, 'gap' => 0],
                ['entered' => 2024, 'left' => 2025, 'result' => 'withdrawn', 'label' => '退学', 'years' => 2, 'department' => '情報処理科', 'year' => 2025, 'grade' => 1, 'gap' => 3],
            ],
            array_map(fn (array $leaver): array => array_diff_key($leaver, ['trend' => true]), $similar['leavers']),
        );
        // グラフは、いまの生徒にはまだ来ていない月も出す（4月 100% … 2月 20%）
        $this->assertSame([100, 90, 90, 80, null, 70, 60, 50, 40, 30, 20, null], array_column($similar['leavers'][0]['trend']['present'], 'rate'));
        $this->assertSame([0, 10, 10, 20, null, 30, 40, 50, 60, 70, 80, null], array_column($similar['leavers'][0]['trend']['absent'], 'rate'));

        $response->assertSeeInOrder(['現時点で推移が似ている卒業生・退学生', '2024年度', '2025年度（卒業）', '2024年度（1年生のとき）の推移', '平均0ポイント', '出席率', '公欠率', '遅刻率', '欠席率', '現時点', '2025年度（退学）', '2年目まで'])
            ->assertDontSee($graduate->name)->assertDontSee($graduate->student_number)
            ->assertDontSee($dropout->name)->assertDontSee($dropout->student_number);
    }

    // 2年生のときの推移は、いま1年生の生徒とは比べない
    public function test_compares_only_the_same_grade(): void
    {
        $this->leaver([[2024, 1, 'promoted'], [2025, 2, 'graduated']], [2025 => [...self::SLIPPING, 5, 5, 5]]);

        $this->page()->assertSee('見つかりませんでした');
    }

    // 年度の途中の退学：退学した日から出る。今年度の途中で退学した本人は、本人の去年の推移とは比べない
    public function test_withdrawal_during_this_year(): void
    {
        $dropout = $this->leaver([[2025, 1, 'repeated'], [2026, 1, 'withdrawn']], [2025 => [...self::SLIPPING, 5, 5, 5]]);
        $leave = StudentLeave::query()->create(['student_id' => $dropout->id, 'type' => 'withdrawal', 'start_date' => '2026-12-17']);
        $this->assertCount(0, $this->page()->viewData('similar')['leavers']);

        $leave->update(['start_date' => self::TODAY]);
        $this->assertCount(1, $this->page()->viewData('similar')['leavers']);

        $this->class->enrollments()->where('student_id', $this->student->id)->update(['result' => 'withdrawn']);
        StudentLeave::query()->create(['student_id' => $this->student->id, 'type' => 'withdrawal', 'start_date' => self::TODAY]);
        $this->enroll($this->student, 2025, 1, 'repeated');
        $this->attendYear($this->student, 2025, [...self::SLIPPING, 5, 5, 5]);
        $similar = $this->page()->viewData('similar');
        $this->assertCount(1, $similar['leavers']);
        $this->assertSame(2025, $similar['leavers'][0]['entered']);
    }

    // 画面を開いたときには、過去の年度を数えない（夜に数えたものを読むだけ）。数えていない年度があれば、そう出す
    public function test_the_page_never_counts_past_years(): void
    {
        $this->leaver([[2024, 1, 'promoted'], [2025, 2, 'graduated']], [2024 => [...self::SLIPPING, 5, 5, 5]]);
        $this->leaver([[2025, 1, 'withdrawn']], [2025 => [...self::SLIPPING, 5, 5, 5]]);
        $read = [];
        DB::listen(function ($query) use (&$read): void {
            if (preg_match('/from ["`](attendances|attendance_month_stats)["`]/', $query->sql) === 1
                && array_intersect([$this->subjects[2024]->id, $this->subjects[2025]->id], $query->bindings) !== []) {
                $read[] = $query->sql;
            }
        });

        $response = $this->page(count: false)->assertSee('まだ集計していない年度があります')->assertDontSee('見つかりませんでした');
        $this->assertSame(['enough' => true, 'complete' => false, 'leavers' => []], $response->viewData('similar'));

        $this->countPastYears();
        $this->assertNotSame([], $read);
        $read = [];
        $response = $this->page(count: false)->assertDontSee('まだ集計していない年度があります');
        $this->assertCount(2, $response->viewData('similar')['leavers']);
        $this->assertSame([], $read);
    }

    // 記録が3か月分たまるまでは比べない
    public function test_waits_until_enough_months_are_recorded(): void
    {
        $this->leaver([[2025, 1, 'graduated']], [2025 => [...self::SLIPPING, 5, 5, 5]]);
        DB::table('attendances')->where('student_id', $this->student->id)->where('date', '>=', '2026-06-01')->delete();
        DB::table('attendances')->where('subject_id', $this->subjects[2026]->id)->where('date', '>=', '2026-06-01')->delete();

        $this->page()->assertSee('3か月分たまると、表示します');
    }

    // 担任でない先生（担当授業の分だけを見ている）には出さない
    public function test_is_not_shown_to_subject_teachers(): void
    {
        $this->leaver([[2025, 1, 'graduated']], [2025 => [...self::SLIPPING, 5, 5, 5]]);
        $other = $this->actingAsTeacher();
        $this->subjects[2026]->teachers()->attach($other->id);

        $response = $this->page();
        $this->assertNull($response->viewData('similar'));
        $response->assertSee('担任ではないため、表示しません')->assertDontSee('（卒業）');
    }

    // $count … 開く前に、夜の集計を動かすか
    private function page(bool $count = true): \Illuminate\Testing\TestResponse
    {
        if ($count) {
            $this->countPastYears();
        }

        return $this->get(route('teacher.analyses.student', $this->student))->assertOk();
    }

    // 夜の集計
    private function countPastYears(): void
    {
        $this->artisan('attendance:past-trends')->assertSuccessful();
    }

    /**
     * 在籍と、年度ごとの欠席の数（10コマのうち。self::MONTHS の順）から、生徒を作る
     *
     * @param  list<array{int, int, string|null}>  $enrollments  [年度, 学年, 結果]
     * @param  array<int, list<int>>  $absences
     */
    private function leaver(array $enrollments, array $absences): Student
    {
        $student = StudentFactory::new()->create();
        foreach ($enrollments as [$year, $grade, $result]) {
            $this->enroll($student, $year, $grade, $result);
        }
        foreach ($absences as $year => $counts) {
            $this->attendYear($student, $year, $counts);
        }

        return $student;
    }

    private function enroll(Student $student, int $year, int $grade, ?string $result, ?int $classId = null): Enrollment
    {
        return EnrollmentFactory::new()->create([
            'student_id' => $student->id,
            'academic_year_id' => $this->yearOf($year)->id,
            'department_id' => $this->department->id,
            'grade' => $grade,
            'result' => $result,
            'school_class_id' => $classId,
        ]);
    }

    /** @param  list<int>  $absences */
    private function attendYear(Student $student, int $year, array $absences): void
    {
        $this->subjects[$year] ??= SubjectFactory::new()->create(['academic_year_id' => $this->yearOf($year)->id]);
        $this->subjects[$year]->students()->attach($student->id);
        $rows = [];
        foreach ($absences as $i => $absent) {
            $month = self::MONTHS[$i];
            for ($n = 1; $n <= 10; $n++) {
                $rows[] = [
                    'student_id' => $student->id,
                    'subject_id' => $this->subjects[$year]->id,
                    'date' => CarbonImmutable::create($month >= 4 ? $year : $year + 1, $month, $n <= 5 ? 10 : 11)->toDateString(),
                    'period' => $n <= 5 ? $n : $n - 5, // 10日と11日に、5限ずつ
                    'status' => $n > 10 - $absent ? 'absent' : 'present',
                    'method' => 'manual',
                ];
            }
        }
        DB::table('attendances')->insert($rows);
    }

    private function yearOf(int $year): AcademicYear
    {
        return AcademicYear::query()->where('year', $year)->first() ?? AcademicYearFactory::new()->forYear($year)->create();
    }
}
