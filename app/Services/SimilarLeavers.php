<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentResult;
use App\Enums\StudentLeaveType;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\StudentLeave;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * 今年度の出席率・公欠率・遅刻率・欠席率の推移が、いまの時点で似ている卒業生・退学生を探す（生徒の分析の「推移」）
 *
 * 比べる相手
 *   ・卒業・退学した生徒（最後の在籍の結果が、卒業か退学。年度の途中で決まっていても、まだ通っている間は入れない）
 *   ・いまの生徒と同じ学年だった年度の推移と比べる（同じ学年を2回した生徒は、似ているほうの年度）
 *   ・終わった年度の分だけ。新しいほうから MAX_YEARS 年度まで（今年度の途中で退学した生徒の、今年度の分は比べない）
 *
 * 似ているかの決め方（gap()。単位はポイント）
 *   いまの生徒に記録がある月ごとに、4つの割合の差のうち、いちばん大きいものをとり、月の平均を出す。小さいほど似ている
 *   ・平均が MAX_GAP を超える生徒は「似ている」とはいえないので、出さない
 *     出席率が低い生徒ほど月ごとの上下が大きく、差も大きくなるので、厳しくしすぎると、だれも出なくなる。どのくらい似ているかは、画面に差を出して先生が見る
 *   ・いまの生徒の記録が MIN_MONTHS か月分たまるまでは、比べない（1〜2か月では、だれとでも似てしまう）
 *   ・相手の記録が、比べる月の3分の2に足りなければ、比べない（年度の初めに退学した生徒など）
 *
 * 返すもの（find()）に、名前・学籍番号・生徒の ID は入れない（画面には、どの生徒かがわかるものを出さない）
 *
 * 過去の年度の推移は、夜のうちに数えて表に入れてある（PastYearTrends）。ここでは読んで比べるだけで、出欠の記録は読まない
 *   画面を開いたときに数えると、先生が同時に開いたときに PHP のワーカーがふさがって、受付が止まるため
 *   まだ数えていない年度があれば、その年度は比べない（complete が false）
 *
 * @phpstan-type Rates array<string, array<string, int|null>>
 * @phpstan-type Leaver array{entered: int, left: int, result: string, label: string, years: int, department: string, year: int, grade: int, gap: int, trend: array<string, list<array{label: string, rate: int|null}>>}
 */
final readonly class SimilarLeavers
{
    public const COUNT = 3; // 何人まで出すか

    public const MAX_YEARS = 5; // 何年度前の分まで比べるか

    public const MIN_MONTHS = 3; // 比べるのに必要な月の数

    public const MAX_GAP = 20; // これより差が大きければ、似ているとはみなさない（ポイント）

    private const COVERAGE = 2 / 3; // 相手の記録が、比べる月のどれだけにあればよいか

    public function __construct(
        private PastYearTrends $pastTrends,
        private ClockInterface $clock,
    ) {}

    /**
     * 似ている順に COUNT 人まで
     *   enough   … 比べるだけの月がたまっているか
     *   complete … 比べる年度が、すべて数えてあるか（false なら、次の夜に数える。PastYearTrends）
     *
     * @param  Collection<int, AttendanceRecord>  $records  いまの生徒の、今年度のすべての授業の出欠
     * @param  int  $grade  いまの生徒の、今年度の学年
     * @return array{enough: bool, complete: bool, leavers: list<Leaver>}
     */
    public function find(Student $student, Collection $records, AcademicYear $year, int $grade): array
    {
        $now = self::compact(AttendanceStats::monthlyTrend($records, AttendanceStats::yearMonths($year)));
        $months = array_keys(array_filter($now['excused'], static fn (?int $rate): bool => $rate !== null)); // 記録がある月（公欠率は、記録があれば必ず出る）
        if (count($months) < self::MIN_MONTHS) {
            return ['enough' => false, 'complete' => true, 'leavers' => []];
        }

        $leavers = $this->leavers();
        unset($leavers[$student->id]); // 本人は入れない（留年したあと、今年度の途中で退学した生徒の画面で、本人の去年の推移が出ないように）
        $years = $this->yearsToCompare($leavers, $grade);

        // 生徒ごとの、いちばん似ている年度（生徒ID => 差・年度・推移）
        $best = [];
        $trends = $this->pastTrends->load($years, $grade);
        foreach ($years as $past) {
            foreach (array_intersect_key($trends[$past->id] ?? [], $leavers) as $studentId => $trend) {
                $gap = self::gap($now, $trend, $months);
                if ($gap !== null && $gap <= self::MAX_GAP && $gap < ($best[$studentId]['gap'] ?? INF)) {
                    $best[$studentId] = ['gap' => $gap, 'year' => $past->year, 'trend' => $trend];
                }
            }
        }
        uasort($best, static fn (array $a, array $b): int => [$a['gap'], $b['year']] <=> [$b['gap'], $a['year']]); // 差が小さい順。同じなら新しい年度から

        $found = [];
        foreach (array_slice($best, 0, self::COUNT, true) as $studentId => $match) {
            $found[] = [
                ...$leavers[$studentId]['profile'],
                'year' => $match['year'],
                'grade' => $grade,
                'gap' => (int) round($match['gap']),
                'trend' => array_map(static fn (array $line): array => array_map(
                    static fn (string $label, ?int $rate): array => ['label' => $label, 'rate' => $rate],
                    array_keys($line),
                    $line,
                ), $match['trend']),
            ];
        }

        return ['enough' => true, 'complete' => count($trends) === $years->count(), 'leavers' => $found];
    }

    /**
     * 卒業・退学した生徒と、画面に出す項目・学年ごとの年度
     *   entered … 入学した年度。最初の在籍が1年でなければ（途中から登録した生徒）、学年の分だけさかのぼる
     *   years   … 入学した年度から、卒業・退学した年度まで（留年した年も入る）
     *
     * @return array<int, array{profile: array{entered: int, left: int, result: string, label: string, years: int, department: string}, years_of_grade: array<int, list<int>>}> 生徒ID => …
     */
    private function leavers(): array
    {
        $today = $this->today();

        // 最後の在籍の結果が、卒業か退学の生徒（年度が終わっているか、退学の日を過ぎている）
        $last = DB::table('enrollments')
            ->join('academic_years', 'academic_years.id', '=', 'enrollments.academic_year_id')
            ->join('departments', 'departments.id', '=', 'enrollments.department_id')
            ->whereIn('enrollments.result', [EnrollmentResult::Graduated, EnrollmentResult::Withdrawn])
            ->whereNotExists(static fn (QueryBuilder $later): QueryBuilder => $later->selectRaw('1')
                ->from('enrollments as later')
                ->join('academic_years as later_years', 'later_years.id', '=', 'later.academic_year_id')
                ->whereColumn('later.student_id', 'enrollments.student_id')
                ->whereColumn('later_years.year', '>', 'academic_years.year'))
            ->where(static fn (QueryBuilder $left): QueryBuilder => $left
                ->where('academic_years.end_date', '<', $today)
                ->orWhereExists(static fn (QueryBuilder $leave): QueryBuilder => StudentLeave::whereCovers($leave->selectRaw('1')
                    ->from('student_leaves')
                    ->whereColumn('student_leaves.student_id', 'enrollments.student_id')
                    ->where('student_leaves.type', StudentLeaveType::Withdrawal), $today)))
            ->get(['enrollments.student_id', 'enrollments.result', 'academic_years.year', 'departments.name'])
            ->keyBy('student_id');

        // 学年ごとの年度（卒業・退学した生徒の、すべての在籍。古い順）
        $history = [];
        foreach ($last->keys()->chunk(1000) as $ids) {
            Enrollment::query()
                ->join('academic_years', 'academic_years.id', '=', 'enrollments.academic_year_id')
                ->whereIn('enrollments.student_id', $ids)
                ->orderBy('academic_years.year')
                ->toBase()
                ->get(['enrollments.student_id', 'enrollments.grade', 'academic_years.year'])
                ->each(static function (object $row) use (&$history): void {
                    $history[self::int($row->student_id)][] = [self::int($row->grade), self::int($row->year)];
                });
        }

        $leavers = [];
        foreach ($last as $row) {
            $enrollments = $history[self::int($row->student_id)] ?? [];
            if ($enrollments === []) {
                continue; // $last に在籍があるので、ここには来ない
            }
            [$firstGrade, $firstYear] = $enrollments[0];
            $entered = $firstYear - ($firstGrade - 1);
            $left = self::int($row->year);
            $result = is_string($row->result) ? $row->result : ''; // DB::table() で読むので、Enum ではなく文字のまま

            $yearsOfGrade = [];
            foreach ($enrollments as [$grade, $year]) {
                $yearsOfGrade[$grade][] = $year;
            }
            $leavers[self::int($row->student_id)] = [
                'profile' => [
                    'entered' => $entered,
                    'left' => $left,
                    'result' => $result,
                    'label' => EnrollmentResult::tryFrom($result)?->label() ?? $result, // 卒業・退学
                    'years' => $left - $entered + 1,
                    'department' => is_string($row->name) ? $row->name : '',
                ],
                'years_of_grade' => $yearsOfGrade,
            ];
        }

        return $leavers;
    }

    /**
     * 比べる年度：終わった年度のうち、卒業・退学した生徒がその学年だった年度（新しい順に MAX_YEARS 個まで）
     *
     * @param  array<int, array{years_of_grade: array<int, list<int>>, ...}>  $leavers
     * @return EloquentCollection<int, AcademicYear>
     */
    private function yearsToCompare(array $leavers, int $grade): EloquentCollection
    {
        $years = [];
        foreach ($leavers as $leaver) {
            foreach ($leaver['years_of_grade'][$grade] ?? [] as $year) {
                $years[$year] = true;
            }
        }

        return AcademicYear::query()
            ->whereIn('year', array_keys($years))
            ->where('end_date', '<', $this->today())
            ->orderByDesc('year')
            ->limit(self::MAX_YEARS)
            ->get();
    }

    /**
     * 2つの推移の差（いちばん上の説明を参照）。比べられる月が足りなければ null
     *
     * @param  Rates  $now
     * @param  Rates  $past
     * @param  list<string>  $months  比べる月（'4月' など）
     */
    private static function gap(array $now, array $past, array $months): ?float
    {
        $gaps = [];
        foreach ($months as $month) {
            $diffs = [];
            foreach ($now as $line => $rates) {
                $theirs = $past[$line][$month] ?? null;
                if ($rates[$month] !== null && $theirs !== null) {
                    $diffs[] = abs($rates[$month] - $theirs);
                }
            }
            if ($diffs !== []) {
                $gaps[] = max($diffs);
            }
        }

        return count($gaps) >= max(self::MIN_MONTHS, count($months) * self::COVERAGE) ? array_sum($gaps) / count($gaps) : null;
    }

    /**
     * グラフの4本分の点を、月 => 割合 にする（PastYearTrends の形に合わせる・月どうしを比べやすくする）
     *
     * @param  array<string, list<array{label: string, rate: int|null}>>  $trend  AttendanceStats::monthlyTrend()
     * @return Rates
     */
    private static function compact(array $trend): array
    {
        return array_map(static fn (array $line): array => array_column($line, 'rate', 'label'), $trend);
    }

    private function today(): string
    {
        return CarbonImmutable::instance($this->clock->now())->toDateString();
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
