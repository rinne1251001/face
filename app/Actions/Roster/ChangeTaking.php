<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * 受講を始める・やめる（student_subject の期間を変える、ただ1つの場所。期間の意味は TakingPeriod）
 *   授業の画面（SyncSubjectStudents）・クラスの画面（SyncClassSubjects）・生徒の画面（SyncStudentSubjects）と、生徒の一斉追加が使う
 *   呼ぶ側のトランザクションの中で呼ぶ（ここでは始めない）。名簿の版を上げるのも、呼ぶ側
 *
 * いつから変わるか（日付を決めていないとき。changeDays()）
 *   ・きのうまでに、その授業の出欠を1件でも取っている … 今日から（今日から受ける ／ きのうまで受けた）
 *   ・まだ取っていない・年度の外（前の年度を直す・次の年度の準備） … 年度の最初から（最初から受ける ／ 最初から受けていない）
 *     年度の初めや、時間割を作っている途中の変更で、受講の期間が細かく分かれないように
 *   受講を始める日は、授業の画面の「生徒入力」で、生徒ごとに変えられる
 */
final readonly class ChangeTaking
{
    private const CHUNK = 500; // 人数が多くても、1回の SQL が長くなりすぎないように分ける

    public function __construct(private ClockInterface $clock) {}

    /**
     * 受講を始める（すでに受けている生徒は、そのまま。$starts に日付があれば、その日からに直す）
     *   前にやめた期間とつながる・重なるときは、1つの期間にまとめる（まちがって外して、すぐに戻したとき など）
     *
     * @param  list<int>  $subjectIds
     * @param  list<int>  $studentIds
     * @param  array<int, string>  $starts  生徒ID => 受講を始める日（'Y-m-d' か FROM_START）。ない生徒は changeDays()
     * @return int 新しく受け始めた数（生徒 × 授業。日付を直しただけの分は数えない）
     */
    public function start(array $subjectIds, array $studentIds, array $starts = []): int
    {
        if ($subjectIds === [] || $studentIds === []) {
            return 0;
        }

        $defaults = $this->changeDays($subjectIds);
        $started = 0;
        foreach ($subjectIds as $subjectId) {
            foreach (array_chunk($studentIds, self::CHUNK) as $chunk) {
                $periods = $this->periodsOf($subjectId, $chunk);
                $changed = [];
                $rows = [];
                foreach ($chunk as $studentId) {
                    $ended = array_values(array_filter($periods[$studentId] ?? [], static fn (array $period): bool => $period[1] !== TakingPeriod::NO_END));
                    $current = array_values(array_filter($periods[$studentId] ?? [], static fn (array $period): bool => $period[1] === TakingPeriod::NO_END))[0][0] ?? null;
                    $start = $starts[$studentId] ?? $current ?? $defaults[$subjectId];
                    if ($current === $start) {
                        continue;
                    }

                    // つながる期間（やめた日の次の日までに、また始める）は、1つにまとめる
                    [$start, $ended] = self::join($start, $ended);
                    $changed[] = $studentId;
                    foreach ([...$ended, [$start, TakingPeriod::NO_END]] as [$from, $to]) {
                        $rows[] = ['student_id' => $studentId, 'subject_id' => $subjectId, 'starts_on' => $from, 'ends_on' => $to];
                    }
                    $started += $current === null ? 1 : 0;
                }
                if ($changed === []) {
                    continue;
                }

                if (array_intersect_key($periods, array_flip($changed)) !== []) {
                    DB::table(TakingPeriod::TABLE)->where('subject_id', $subjectId)->whereIn('student_id', $changed)->delete();
                }
                foreach (array_chunk($rows, self::CHUNK) as $insert) {
                    DB::table(TakingPeriod::TABLE)->insertOrIgnore($insert); // 同時に、ほかの画面から同じ生徒が受け始めていたら、その行を残す
                }
            }
        }

        return $started;
    }

    /**
     * 受講をやめる（行は消さずに、最後の日を入れる。それまでの出欠は、表にも集計にも残る）
     *   受け始めた日より前にやめるなら、受けていなかったことになるので、行を消す（今日まちがって足した生徒を、今日外した など）
     *
     * @param  list<int>  $subjectIds
     * @param  list<int>  $studentIds
     * @param  bool  $never  最初から受けていなかったことにする（登録の間違い）
     * @return int やめた数（生徒 × 授業）
     */
    public function stop(array $subjectIds, array $studentIds, bool $never = false): int
    {
        if ($subjectIds === [] || $studentIds === []) {
            return 0;
        }

        $days = $this->changeDays($subjectIds);
        $stopped = 0;
        foreach ($subjectIds as $subjectId) {
            foreach (array_chunk($studentIds, self::CHUNK) as $chunk) {
                $rows = static fn () => DB::table(TakingPeriod::TABLE)->where('subject_id', $subjectId)->whereIn('student_id', $chunk);
                $current = static fn () => $rows()->where('ends_on', TakingPeriod::NO_END);
                if ($never) {
                    $stopped += $current()->count();
                    $rows()->delete();

                    continue;
                }
                $day = $days[$subjectId];
                if ($day !== TakingPeriod::FROM_START) {
                    $stopped += $current()->where('starts_on', '<', $day)->update(['ends_on' => CarbonImmutable::parse($day)->subDay()->toDateString()]);
                }
                $stopped += $current()->delete();
            }
        }

        return $stopped;
    }

    /**
     * 日付を決めないで受講を変えたとき、いつから変わるか（いちばん上の説明を参照）
     *
     * @param  list<int>  $subjectIds
     * @return array<int, string> 授業ID => 'Y-m-d'（年度の最初からなら FROM_START）
     */
    public function changeDays(array $subjectIds): array
    {
        $today = CarbonImmutable::instance($this->clock->now())->toDateString();
        $days = array_fill_keys($subjectIds, TakingPeriod::FROM_START);
        foreach (array_chunk($subjectIds, self::CHUNK) as $chunk) {
            DB::table('subjects')
                ->join('academic_years', 'academic_years.id', '=', 'subjects.academic_year_id')
                ->whereIn('subjects.id', $chunk)
                ->where('academic_years.start_date', '<', $today)
                ->where('academic_years.end_date', '>=', $today)
                ->whereExists(static fn (Builder $held): Builder => $held->selectRaw('1')->from('attendances')
                    ->whereColumn('attendances.subject_id', 'subjects.id')
                    ->where('attendances.date', '<', $today))
                ->pluck('subjects.id')
                ->each(static function (mixed $id) use (&$days, $today): void {
                    if (is_numeric($id)) {
                        $days[(int) $id] = $today;
                    }
                });
        }

        return $days;
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<int, list<array{0: string, 1: string}>> 生徒ID => 受講の期間
     */
    private function periodsOf(int $subjectId, array $studentIds): array
    {
        $periods = [];
        foreach (DB::table(TakingPeriod::TABLE)->where('subject_id', $subjectId)->whereIn('student_id', $studentIds)->orderBy('starts_on')->get() as $row) {
            if (is_numeric($row->student_id)) {
                $periods[(int) $row->student_id][] = TakingPeriod::of($row);
            }
        }

        return $periods;
    }

    /**
     * 新しく始める日と、やめた期間のうち、つながる・重なるものを1つにまとめる
     *
     * @param  list<array{0: string, 1: string}>  $ended
     * @return array{0: string, 1: list<array{0: string, 1: string}>} [始める日, 残る（離れている）やめた期間]
     */
    private static function join(string $start, array $ended): array
    {
        usort($ended, static fn (array $a, array $b): int => $b[1] <=> $a[1]); // 新しい順に調べる（まとめて始める日が早くなると、さらに前の期間ともつながるため）
        $apart = [];
        foreach ($ended as $period) {
            if (CarbonImmutable::parse($period[1])->addDay()->toDateString() >= $start) {
                $start = min($start, $period[0]);
            } else {
                $apart[] = $period;
            }
        }

        return [$start, $apart];
    }
}
