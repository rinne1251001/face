<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\Subject;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * 終わった年度の、生徒ごとの推移（月別の出席率・公欠率・遅刻率・欠席率）を数えて、取っておく（past_year_trends）
 *   生徒の分析の「推移が似ている卒業生・退学生」（SimilarLeavers）で使う。数え方は、画面のほかの出席率と同じ（AttendanceStats）
 *
 *   画面を開いたときには数えない。1つの年度の1つの学年でも数秒かかり、先生が同時に開くと、PHP のワーカーがふさがって受付が止まるため
 *   数えるのは refresh() だけで、次のどちらかから呼ぶ
 *     ・cron … 毎日 1:00 の attendance:past-trends（App\Console\Commands\BuildPastTrends）
 *     ・cron がない環境 … 1日1回の掃除のあと（App\Jobs\PruneExpiredRecords。授業の時間帯には動かない）
 *
 *   年度・学年ごとに1行。もう数えてあって、もとの状態（source()）が同じなら、数え直さない
 *     終わった年度は読み取り専用なので、ふだんは年に1回（年度が終わった次の夜）だけになる
 *     管理者が過去の年度の編集を許可したら、戻すまでは毎日、戻したら次の1回、数え直す
 *   過去の年度をほかの方法で直したとき（データベースを直接直した など）は、attendance:past-trends --fresh で数え直す
 *
 * @phpstan-type Rates array<string, array<string, int|null>>
 */
final readonly class PastYearTrends
{
    private const TABLE = 'past_year_trends';

    private const FORMAT = 2; // 2 … 時間割は、その日の時間割で決める。payload の形・数え方を変えたら上げる（source に入れるので、数え直しになる）

    public function __construct(
        private AttendanceStats $stats,
        private ClockInterface $clock,
    ) {}

    /**
     * 取ってある推移（まだ数えていない年度は入れない）
     *
     * @param  iterable<AcademicYear>  $years
     * @return array<int, array<int, Rates>> 年度ID => 生徒ID => 線（present など）=> 月（'4月' など）=> 割合
     */
    public function load(iterable $years, int $grade): array
    {
        $months = [];
        foreach ($years as $year) {
            $months[$year->id] = array_values(AttendanceStats::yearMonths($year));
        }

        $trends = [];
        foreach (DB::table(self::TABLE)->whereIn('academic_year_id', array_keys($months))->where('grade', $grade)
            ->where('source', 'like', 'f'.self::FORMAT.':%') // 前の形で取ってある分は、数え直すまで使わない
            ->get(['academic_year_id', 'payload']) as $row) {
            $yearId = is_numeric($row->academic_year_id) ? (int) $row->academic_year_id : 0;
            $trends[$yearId] = self::decode(is_string($row->payload) ? $row->payload : '', $months[$yearId] ?? []);
        }

        return $trends;
    }

    /**
     * 終わった年度のうち、まだ数えていない・もとの状態が変わった分を数える（新しい年度から）
     *
     * @param  float|null  $budgetSeconds  数え続けてよい秒数（過ぎたら、授業の区切りでやめる。残りは次に呼ばれたときに続ける。null なら最後まで）
     * @param  bool  $fresh  もう数えてある分も、すべて数え直すか
     * @param  (Closure(AcademicYear, int, int): void)|null  $onBuilt  1つ数え終わるたびに呼ぶ（年度, 学年, 生徒の人数）
     * @return bool すべて数え終わったか
     */
    public function refresh(?float $budgetSeconds = null, bool $fresh = false, ?Closure $onBuilt = null): bool
    {
        $deadline = $budgetSeconds === null ? null : microtime(true) + $budgetSeconds;
        $today = CarbonImmutable::instance($this->clock->now())->startOfDay();

        foreach (AcademicYear::query()->where('end_date', '<', $today->toDateString())->orderByDesc('year')->get() as $year) {
            $source = $this->source($year, $today);
            foreach (Enrollment::query()->where('academic_year_id', $year->id)->distinct()->orderBy('grade')->pluck('grade') as $value) {
                $grade = is_numeric($value) ? (int) $value : 0;
                if (! $fresh && DB::table(self::TABLE)->where('academic_year_id', $year->id)->where('grade', $grade)->value('source') === $source) {
                    continue;
                }
                $trends = $this->build($year, $grade, $deadline);
                if ($trends === null) {
                    return false;
                }
                $this->save($year, $grade, $source, $trends);
                if ($onBuilt !== null) {
                    $onBuilt($year, $grade, count($trends));
                }
            }
        }

        return true;
    }

    /**
     * もとの状態の印（数えたときと違えば、数え直す）
     *   ・その年度の出欠を先生が変えた回数（attendance_month_stats の revision。AttendanceMonthStats::touch()）
     *   ・年度の行を最後に変えた時刻（管理者が編集を許可した・戻したときに変わる）
     *   ・編集を許可している間は、今日の日付（在籍や休学などを、いつ変えたかはわからないので、毎日数え直す）
     *   数える前に読む（数えている間に変わったら、次に呼ばれたときに数え直すように）
     */
    private function source(AcademicYear $year, CarbonImmutable $today): string
    {
        $revision = DB::table('attendance_month_stats')->whereIn('subject_id', $year->subjects()->select('id'))->sum('revision');

        return sprintf(
            'f%d:r%d:u%d%s',
            self::FORMAT,
            (int) $revision,
            $year->updated_at->timestamp ?? 0,
            $year->unlocked_at === null ? '' : ':open'.$today->format('Ymd'),
        );
    }

    /**
     * ある年度の、ある学年だった生徒全員の推移。$deadline を過ぎたら null
     *   終わった月の集計は、授業ごとに取っておかれる（AttendanceMonthStats）ので、途中でやめても、次は続きから進む
     *
     * @return array<int, array<string, list<int|null>>>|null 生徒ID => 線 => 割合（年度の月の順）
     */
    private function build(AcademicYear $year, int $grade, ?float $deadline): ?array
    {
        $inGrade = static fn (Builder $enrollment): Builder => $enrollment
            ->where('academic_year_id', $year->id)
            ->where('grade', $grade);
        $studentIds = Student::query()->whereHas('enrollments', $inGrade)->pluck('id', 'id');
        $subjects = Subject::query()
            ->where('academic_year_id', $year->id)
            ->whereHas('everStudents', static fn (Builder $student): Builder => $student->whereHas('enrollments', $inGrade))
            ->with(['academicYear', 'schedules', 'pastSchedules'])
            ->get();

        $stats = clone $this->stats; // 集計した授業を覚えておく入れ物を、学年ごとに分ける（数え終えたら捨てる）
        $records = [];
        foreach ($subjects as $subject) {
            foreach ($stats->forSubject($subject) as $record) {
                if ($studentIds->has($record->student_id)) {
                    $records[$record->student_id][] = $record;
                }
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                return null;
            }
        }

        $months = AttendanceStats::yearMonths($year);

        return array_map(static fn (array $own): array => array_map(
            static fn (array $line): array => array_column($line, 'rate'),
            AttendanceStats::monthlyTrend(collect($own), $months),
        ), $records);
    }

    /** @param  array<int, array<string, list<int|null>>>  $trends  build() */
    private function save(AcademicYear $year, int $grade, string $source, array $trends): void
    {
        DB::table(self::TABLE)->upsert(
            [[
                'academic_year_id' => $year->id,
                'grade' => $grade,
                'source' => $source,
                'payload' => json_encode((object) $trends, JSON_THROW_ON_ERROR),
                'built_at' => CarbonImmutable::instance($this->clock->now()),
            ]],
            ['academic_year_id', 'grade'],
            ['source', 'payload', 'built_at'],
        );
    }

    /**
     * @param  list<string>  $months
     * @return array<int, Rates>
     */
    private static function decode(string $payload, array $months): array
    {
        $trends = [];
        foreach ((array) json_decode($payload, true) as $studentId => $lines) {
            if (! is_int($studentId) || ! is_array($lines)) {
                continue;
            }
            foreach ($lines as $line => $rates) {
                foreach ($months as $i => $month) {
                    $rate = is_array($rates) ? ($rates[$i] ?? null) : null;
                    $trends[$studentId][(string) $line][$month] = is_int($rate) ? $rate : null;
                }
            }
        }

        return $trends;
    }
}
