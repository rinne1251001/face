<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ManualChange;
use App\Enums\AttendanceStatus;
use App\Jobs\PruneExpiredRecords;
use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\Subject;
use App\Services\PastYearTrends;
use App\Services\Retention\RecordPruning;
use Carbon\CarbonImmutable;
use Database\Factories\AcademicYearFactory;
use Database\Factories\DepartmentFactory;
use Database\Factories\EnrollmentFactory;
use Database\Factories\StudentFactory;
use Database\Factories\SubjectFactory;
use Database\Factories\TeacherFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 終わった年度の推移を、夜に数えて取っておく（PastYearTrends・attendance:past-trends）
 *   今日は 2026-12-16。どの年度にも、4月10日の1限だけの授業がある（1年生1人が出席）
 */
class PastYearTrendsTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Student $student;

    /** @var array<int, AcademicYear> */
    private array $years = [];

    /** @var array<int, Subject> */
    private array $subjects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpSchool('17:00:00');
        $this->student = StudentFactory::new()->create();
        $department = DepartmentFactory::new()->create();
        foreach ([2024, 2025, 2026] as $year) {
            $this->years[$year] = AcademicYear::query()->where('year', $year)->first() ?? AcademicYearFactory::new()->forYear($year)->create();
            $this->subjects[$year] = SubjectFactory::new()->create(['academic_year_id' => $this->years[$year]->id]);
            $this->subjects[$year]->students()->attach($this->student->id);
            EnrollmentFactory::new()->create([
                'student_id' => $this->student->id, 'academic_year_id' => $this->years[$year]->id, 'department_id' => $department->id, 'grade' => 1,
            ]);
            DB::table('attendances')->insert([
                'student_id' => $this->student->id, 'subject_id' => $this->subjects[$year]->id, 'date' => "{$year}-04-10", 'period' => 1, 'status' => 'present', 'method' => 'manual',
            ]);
        }
    }

    // はじめの1回は、終わった年度をすべて数える（今年度は数えない）。2回目は、何も数えない
    public function test_counts_each_finished_year_once(): void
    {
        $this->assertSame([2025, 2024], $this->countedYears());
        $this->assertSame(100, $this->april(2025, 'present'));
        $this->assertSame([], $this->countedYears());

        $this->travelTo('2027-04-01 01:00:00'); // 今年度が終わった、次の夜
        $this->assertSame([2026], $this->countedYears());
        $this->assertSame([2026, 2025, 2024], $this->countedYears(['--fresh' => true]));
    }

    // 過去の年度の出席を変えたら、その年度だけを、次の夜に数え直す
    public function test_counts_again_only_the_year_that_changed(): void
    {
        $this->countedYears();
        app(ApplyManualChanges::class)->handle(
            [new ManualChange($this->student->id, $this->subjects[2025]->id, 1, AttendanceStatus::Excused, expected: AttendanceStatus::Present)],
            TeacherFactory::new()->create(),
            CarbonImmutable::parse('2025-04-10'),
        );
        $this->assertSame(100, $this->april(2025, 'present')); // 夜までは、前のまま

        $this->assertSame([2025], $this->countedYears());
        $this->assertSame([null, 100], [$this->april(2025, 'present'), $this->april(2025, 'excused')]);
        $this->assertSame([], $this->countedYears());
    }

    // 編集を許可している間は、毎晩数え直す（在籍・休学などは、いつ変えたかがわからないため）。戻したら、あと1回だけ
    public function test_counts_every_night_while_a_past_year_is_unlocked(): void
    {
        $this->countedYears();
        $this->travelTo('2026-12-16 18:00:00');
        $this->years[2024]->forceFill(['unlocked_at' => now()])->save();
        $this->travelTo('2026-12-17 01:00:00');
        $this->assertSame([2024], $this->countedYears());
        $this->assertSame([], $this->countedYears()); // 同じ日には、1回だけ
        $this->travelTo('2026-12-18 01:00:00');
        $this->assertSame([2024], $this->countedYears());

        $this->travelTo('2026-12-18 09:00:00');
        $this->years[2024]->forceFill(['unlocked_at' => null])->save();
        $this->travelTo('2026-12-19 01:00:00');
        $this->assertSame([2024], $this->countedYears());
        $this->travelTo('2026-12-20 01:00:00');
        $this->assertSame([], $this->countedYears());
    }

    // cron がない環境：1日1回の掃除のあとに進める。時間が足りなければ、次のきっかけで続ける
    public function test_the_daily_cleanup_counts_when_there_is_no_cron(): void
    {
        $pruning = app(RecordPruning::class);
        app(PastYearTrends::class)->refresh(0.0);
        $this->assertSame(0, DB::table('past_year_trends')->count());

        PruneExpiredRecords::dispatchSync(0.0);
        $this->assertTrue($pruning->isDue(CarbonImmutable::now()));

        PruneExpiredRecords::dispatchSync(20.0);
        $this->assertSame(2, DB::table('past_year_trends')->count());
        $this->assertFalse($pruning->isDue(CarbonImmutable::now()));
    }

    /**
     * 夜の集計を動かして、数えた年度を返す（新しい年度から）
     *
     * @param  array<string, mixed>  $options
     * @return list<int>
     */
    private function countedYears(array $options = []): array
    {
        $this->assertSame(0, Artisan::call('attendance:past-trends', $options));
        preg_match_all('/^(\d{4})年度 1年（1人）を数えました。/mu', Artisan::output(), $matches);

        return array_map(intval(...), $matches[1]);
    }

    private function april(int $year, string $line): ?int
    {
        $yearId = $this->years[$year]->id;

        return app(PastYearTrends::class)->load([$this->years[$year]], 1)[$yearId][$this->student->id][$line]['4月'];
    }
}
