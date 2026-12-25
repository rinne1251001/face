<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * 終わった月の、授業ごとの出欠の集計を取っておく（attendance_month_stats。数えるのは AttendanceStats）
 *   分析の画面は、クラスや授業の1年分を集計する。終わった月の数字はもう変わらないのがふつうなので、1回数えたら取っておき、
 *   画面を開いたときに出欠の記録を読むのは、今月の分だけにする
 *
 * 取っておいた集計を使うのは、次の2つが集計したときと同じときだけ（違えば AttendanceStats が数え直して、入れ替える）
 *   ・revision  … 先生が前の月の出欠を変えると +1 される（touch()。ApplyManualChanges が、変更と同じトランザクションの中で呼ぶ）
 *   ・signature … 出欠の記録のほかに、数え方に関わるもの（signature()）
 *                 受講生とそのクラス・受講の期間・その月の休学と退学の期間・時間割の版（授業変更・休校など。TimetableVersion）
 *                 受講生を足した・クラスを替えた・休学をさかのぼって登録した ときも、古い集計は使われない
 *
 * 集計しているあいだに出欠が変わったとき：集計の前に読んだ revision を built_revision に入れるので、
 *   途中で +1 されていれば一致しない（または保存されない）。次に開いたときに数え直す
 * 今月の分は取っておかない（毎日変わるため）。月が変わった直後も、日付が変わる前に始まった受付が残っていることがあるので、1時間は待つ
 */
final readonly class AttendanceMonthStats
{
    private const TABLE = 'attendance_month_stats';

    private const FORMAT = 4; // 4 … 時間割は、その日の時間割で決める（Subject::scheduleOn()）。payload の形・数え方を変えたら上げる（signature に入れるので、前の集計は使われなくなる）

    private const SETTLE_HOURS = 1;

    public function __construct(
        private ClockInterface $clock,
        private TimetableVersion $timetable,
    ) {}

    // もう変わらないとみなす、最後の月の次の月（この月の1日より前の月だけを取っておく。'Y-m'）
    public function openMonth(): string
    {
        return CarbonImmutable::instance($this->clock->now())->subHours(self::SETTLE_HOURS)->format('Y-m');
    }

    /**
     * この日の出欠を変えることを知らせる（出欠の変更と同じトランザクションの中で、出欠の行をロックする前に呼ぶ）
     *   今月の分は取っておかないので、何もしない
     *   授業IDの順に行をロックするので、2人の先生が同時に変えても、デッドロックしにくい
     *
     * @param  list<int>  $subjectIds
     */
    public function touch(array $subjectIds, CarbonImmutable $date): void
    {
        $month = $date->format('Y-m');
        if ($month >= CarbonImmutable::instance($this->clock->now())->format('Y-m')) {
            return;
        }

        $subjectIds = array_values(array_unique($subjectIds));
        sort($subjectIds);
        foreach ($subjectIds as $subjectId) {
            $increment = static fn (): int => DB::table(self::TABLE)->where('subject_id', $subjectId)->where('month', $month)->increment('revision');
            // 行がなくても作る：いま集計しているリクエストが、変える前の数字を、あとから保存できないように
            if ($increment() === 0 && DB::table(self::TABLE)->insertOrIgnore(['subject_id' => $subjectId, 'month' => $month, 'revision' => 1]) === 0) {
                $increment(); // 同時に、ほかの先生が行を作った
            }
        }
    }

    /**
     * 出欠の記録のほかに、その月の数え方に関わるものの印
     *
     * @param  array<int, int|null>  $classOf  受講生 => いまのクラス
     * @param  array<int, list<array{0: int, 1: string, 2: string}>>  $past  受講生 => 前のクラスと期間（PastClass::ofStudents()）
     * @param  array<int, list<array{0: string, 1: string}>>  $taking  受講生 => 受講の期間（TakingPeriod）
     * @param  array<int, list<array{0: string, 1: string|null}>>  $away  受講生 => 休学・退学の期間（StudentLeave::periodsFor()）
     * @param  list<string>  $months
     * @return array<string, string> 月 => 印
     */
    public function signatures(array $classOf, array $past, array $taking, array $away, array $months): array
    {
        ksort($classOf);
        ksort($past);
        ksort($taking);
        ksort($away);
        $base = json_encode([self::FORMAT, $this->timetable->current(), $classOf, $past, $taking], JSON_THROW_ON_ERROR);

        $signatures = [];
        foreach ($months as $month) {
            $inMonth = [];
            foreach ($away as $studentId => $periods) {
                foreach ($periods as [$start, $end]) {
                    if (substr($start, 0, 7) <= $month && ($end === null || substr($end, 0, 7) >= $month)) {
                        $inMonth[] = [$studentId, $start, $end];
                    }
                }
            }
            sort($inMonth);
            $signatures[$month] = hash('sha256', $base.json_encode($inMonth, JSON_THROW_ON_ERROR));
        }

        return $signatures;
    }

    /**
     * 取ってある集計（使えるものだけ rows が入る。revision は、使えない月も含めて、いまの値）
     *
     * @param  array<string, string>  $signatures  月 => いまの印（signatures()）
     * @return array<string, array{revision: int, rows: list<list<int>>|null, lessons: int}> 月 => 集計（行がない月は入れない）
     */
    public function load(int $subjectId, array $signatures): array
    {
        $months = [];
        foreach (DB::table(self::TABLE)->where('subject_id', $subjectId)->whereIn('month', array_keys($signatures))->get() as $row) {
            $month = is_string($row->month) ? $row->month : '';
            $revision = is_numeric($row->revision) ? (int) $row->revision : 0;
            $usable = is_numeric($row->built_revision) && (int) $row->built_revision === $revision
                && $row->signature === ($signatures[$month] ?? null);
            $months[$month] = [
                'revision' => $revision,
                'rows' => $usable && is_string($row->payload) ? self::decode($row->payload) : null,
                'lessons' => is_numeric($row->lessons) ? (int) $row->lessons : 0,
            ];
        }

        return $months;
    }

    /**
     * 数えた集計を取っておく（集計しているあいだに出欠が変わっていたら、保存しない）
     *
     * @param  int|null  $revision  集計する前の revision（load() の値。行がなければ null）
     * @param  list<list<int>>  $rows  [生徒ID, 曜日, 時限, 出席, 遅刻, 公欠, 欠席] の一覧
     */
    public function save(int $subjectId, string $month, string $signature, ?int $revision, array $rows, int $lessons): void
    {
        $values = [
            'built_revision' => $revision ?? 0,
            'signature' => $signature,
            'lessons' => $lessons,
            'payload' => json_encode($rows, JSON_THROW_ON_ERROR),
        ];
        if ($revision === null) {
            DB::table(self::TABLE)->insertOrIgnore(['subject_id' => $subjectId, 'month' => $month, 'revision' => 0] + $values);

            return;
        }
        DB::table(self::TABLE)
            ->where('subject_id', $subjectId)
            ->where('month', $month)
            ->where('revision', $revision)
            ->update($values);
    }

    /** @return list<list<int>>|null 読めなければ null（数え直す） */
    private static function decode(string $payload): ?array
    {
        $rows = [];
        foreach ((array) json_decode($payload, true) as $row) {
            if (! is_array($row) || count($row) !== 7) {
                return null;
            }
            $rows[] = array_map(static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0, array_values($row));
        }

        return $rows;
    }
}
