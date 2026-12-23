<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ManualChange;
use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\AttendanceMonthStats;
use App\Services\AttendanceStats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSchool;
use Tests\TestCase;

/**
 * 終わった月の出欠の集計（AttendanceMonthStats。分析の画面）
 *   2回目からは、終わった月の出欠の記録を読まない。前の月の出欠・受講生・休学を変えたら、数え直す
 */
class AttendanceMonthStatsTest extends TestCase
{
    use BuildsSchool;
    use RefreshDatabase;

    private Subject $subject;

    private Student $a;

    private Student $b;

    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchool('18:00:00'); // 2026-12-16
        $this->teacher = $this->actingAsTeacher();
        $this->subject = $this->wednesdaySubject($this->teacher);
        $this->a = $this->studentOf($this->subject);
        $this->b = $this->studentOf($this->subject);
        foreach (['2026-11-18', '2026-11-25', '2026-12-09'] as $day) {
            $this->present($this->a, $day); // b は記録がないので欠席
        }
    }

    public function test_closed_months_are_read_from_saved_totals(): void
    {
        $first = $this->totals();
        $this->assertSame(['a' => ['2026-11' => [2, 0], '2026-12' => [1, 0]], 'b' => ['2026-11' => [0, 2], '2026-12' => [0, 1]], 'lessons' => 3], $first);

        $from = [];
        DB::listen(function ($query) use (&$from): void {
            if (str_contains($query->sql, 'from "attendances"') || str_contains($query->sql, 'from `attendances`')) {
                $from[] = $query->bindings[1];
            }
        });
        $this->assertSame($first, $this->totals());
        $this->assertSame(['2026-12-01'], $from); // 11月までの記録は読まない
    }

    public function test_manual_change_in_a_closed_month_is_counted_again(): void
    {
        $this->totals();
        app(ApplyManualChanges::class)->handle(
            [new ManualChange($this->b->id, $this->subject->id, 1, AttendanceStatus::Late, expected: null)],
            $this->teacher,
            CarbonImmutable::parse('2026-11-18'),
        );

        $this->assertSame([1, 1], $this->totals()['b']['2026-11']);
        $this->assertSame([1, 1], $this->totals()['b']['2026-11']); // 数え直した集計が、次から使われる
        $this->assertSame(1, (int) DB::table('attendance_month_stats')->where('month', '2026-11')->value('built_revision'));
    }

    // 受講生が増えた・休学をさかのぼって登録したときも、前の集計は使わない
    public function test_roster_and_leave_changes_are_counted_again(): void
    {
        $this->totals();
        StudentLeave::query()->create(['student_id' => $this->b->id, 'type' => 'leave', 'start_date' => '2026-11-20', 'end_date' => '2026-11-30']);
        $this->assertSame([0, 1], $this->totals()['b']['2026-11']);

        $added = $this->studentOf($this->subject);
        $records = app()->make(AttendanceStats::class)->forSubject($this->subject->fresh() ?? $this->subject);
        $this->assertSame(2, $records->where('student_id', $added->id)->where('month', '2026-11')->sum('absent'));
    }

    // 集計しているあいだに、先生が前の月の出欠を変えた：変える前の数字を保存しない
    public function test_totals_counted_before_a_concurrent_change_are_not_saved(): void
    {
        $stats = app(AttendanceMonthStats::class);
        $signature = $stats->signatures([], [], [], [], ['2026-11'])['2026-11'];

        $stats->touch([$this->subject->id], CarbonImmutable::parse('2026-11-18')); // 集計（revision なし＝null）を読んだあとの変更
        $stats->save($this->subject->id, '2026-11', $signature, null, [[$this->a->id, 3, 1, 9, 0, 0, 0]], 9);
        $this->assertNull($stats->load($this->subject->id, ['2026-11' => $signature])['2026-11']['rows']);

        $stats->touch([$this->subject->id], CarbonImmutable::parse('2026-11-18'));
        $stats->save($this->subject->id, '2026-11', $signature, 1, [[$this->a->id, 3, 1, 9, 0, 0, 0]], 9);
        $this->assertNull($stats->load($this->subject->id, ['2026-11' => $signature])['2026-11']['rows']);

        $stats->save($this->subject->id, '2026-11', $signature, 2, [[$this->a->id, 3, 1, 2, 0, 0, 0]], 2);
        $this->assertSame([[$this->a->id, 3, 1, 2, 0, 0, 0]], $stats->load($this->subject->id, ['2026-11' => $signature])['2026-11']['rows']);
    }

    private function present(Student $student, string $day): void
    {
        Attendance::query()->create([
            'student_id' => $student->id,
            'subject_id' => $this->subject->id,
            'date' => $day,
            'period' => 1,
            'status' => AttendanceStatus::Present,
            'method' => AttendanceMethod::Face,
        ]);
    }

    /** @return array{a: array<string, array{int, int}>, b: array<string, array{int, int}>, lessons: int} 月 => [出席＋遅刻, 欠席] */
    private function totals(): array
    {
        $stats = app()->make(AttendanceStats::class); // 画面を開くたびに作り直される
        $subject = $this->subject->fresh() ?? $this->subject;
        $byMonth = fn (Student $student): array => $stats->forSubject($subject)->where('student_id', $student->id)->groupBy('month')
            ->map(fn ($records): array => [(int) $records->sum('present') + (int) $records->sum('late'), (int) $records->sum('absent')])->sortKeys()->all();

        return ['a' => $byMonth($this->a), 'b' => $byMonth($this->b), 'lessons' => $stats->lessonsHeld($subject)];
    }
}
