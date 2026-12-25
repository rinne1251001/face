<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\StudentLeave;
use App\Models\Subject;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * これまでの出席の表（授業の詳細と、分析のクラスの詳細）：いつ・どのコマがあって、だれが出席したか
 *   出欠の決め方は、出席率の数え方（AttendanceStats）と同じ。受けるはずの生徒は ExpectedStudents、コマの受付が終わったかは LessonClosing
 *   年度の途中で時間割を変えた授業は、その日に使っていた時間割で「授業があった日」を決める（Subject::scheduleOn()）
 *   AttendanceStats::history() で作る（出席率と同じ「いま」・同じ受講生を使うため）
 */
final readonly class AttendanceHistory
{
    // これまでの出席の表（lessonCells()）で、記録がないセル
    //   CELL_MISSING … 受けるはずの生徒で、出欠を取って受付が終わったコマ（欠席として数える）
    //   CELL_OFF     … そのコマを受けない生徒（受講を始める前・やめたあと・休学中・退学済み・授業変更で受けないクラス）
    //   まだ出欠を取っていないコマは AttendanceStatus::UNRECORDED
    public const CELL_MISSING = 'missing';

    public const CELL_OFF = 'off';

    // クラスのこれまでの出席（classLessonCells()）で、記録があるセルの強さ（cellRank()。いちばん強い）
    private const RANK_RECORDED = 3;

    public function __construct(
        private SchoolCalendar $calendar,
        private LessonClosing $closing,
        private ExpectedStudents $expected,
        private CarbonImmutable $now, // 判定に使う「いま」（AttendanceStats::now()）
    ) {}

    // ---------- 授業の表（授業の詳細） ----------

    /**
     * ある授業の、これまでに授業があった日（新しい日から順。'Y-m-d'）
     *   時間割どおりの授業がある日（祝日・休校・振替・変則授業・授業変更を反映）と、出欠の記録がある日（手動で記録しただけの日も）
     *   授業の年度の初めから今日まで（今日の分も含む。年度が終わっていれば、年度の終わりまで）
     *
     * @return list<string>
     */
    public function lessonDays(Subject $subject): array
    {
        $range = $this->historyRange($subject);
        if ($range === null) {
            return [];
        }
        [$from, $to] = $range;

        $this->expected->useClassesOn($subject);
        $days = array_fill_keys($this->recordedDays($subject, $from, $to), true);
        for ($date = $to; $date->gte($from); $date = $date->subDay()) {
            $this->expected->useClassesOn($subject, $date->toDateString());
            if ($subject->periodsOn($date) !== []) {
                $days[$date->toDateString()] = true;
            }
        }
        $days = array_map('strval', array_keys($days));
        rsort($days);

        return $days;
    }

    /**
     * 決めた日の、コマ（時限）ごとの生徒の出欠（授業の詳細の「これまでの出席」の表）
     *   時限 … 時間割どおりの時限と、出欠の記録がある時限
     *   出欠の決め方は、出席率の数え方（AttendanceStats）と同じ
     *     記録がある                → その状態（present・late・excused・absent）
     *     記録がなく、受けるはずの生徒 → 記録が1件以上あり、受付が終わったコマなら CELL_MISSING（欠席として数える）
     *                                  それ以外（まだ出欠を取っていない・受付中・これからの時限）なら AttendanceStatus::UNRECORDED
     *     受けない生徒（受講を始める前・やめたあと・休学中・退学済み・授業変更で受けないクラス）で記録がない → CELL_OFF
     *
     * @param  list<string>  $days  lessonDays() の一部（'Y-m-d'）
     * @return array{days: list<array{date: CarbonImmutable, periods: list<int>}>, cells: array<int, array<string, string>>}
     *                                                                                                                       cells … 生徒ID => 「日付|時限」（例：2026-12-16|1） => 出欠
     */
    public function lessonCells(Subject $subject, array $days): array
    {
        $range = $this->historyRange($subject);
        if ($range === null || $days === []) {
            return ['days' => [], 'cells' => []];
        }
        [$from, $to] = $range;
        $this->closing->preload([$subject->id], $from, $to); // 出席URLの受付時間（受付が終わったかの判定に使う）

        // 受講生と、休学・退学の期間（AttendanceStats と同じ）
        $studentIds = array_keys($this->expected->useClassesOn($subject));
        $away = StudentLeave::periodsFor($studentIds, $from, $to);

        // 「日付|時限」 => [生徒ID => 状態]
        $recorded = [];
        Attendance::query()
            ->toBase()
            ->select(['student_id', 'date', 'period', 'status'])
            ->where('subject_id', $subject->id)
            ->whereIn('date', $days)
            ->get()
            ->each(static function (object $row) use (&$recorded): void {
                $day = substr(is_scalar($row->date) ? (string) $row->date : '', 0, 10);
                $period = is_numeric($row->period) ? (int) $row->period : 0;
                $studentId = is_numeric($row->student_id) ? (int) $row->student_id : 0;
                $recorded["{$day}|{$period}"][$studentId] = is_scalar($row->status) ? (string) $row->status : '';
            });

        $result = [];
        $cells = array_fill_keys($studentIds, []);
        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day);
            $this->expected->useClassesOn($subject, $day);
            $periods = $subject->periodsOn($date);
            foreach (array_keys($recorded) as $key) {
                if (str_starts_with($key, "{$day}|")) {
                    $periods[] = (int) substr($key, 11);
                }
            }
            $periods = array_values(array_unique($periods));
            sort($periods);
            $result[] = ['date' => $date, 'periods' => $periods];

            foreach ($periods as $period) {
                $key = "{$day}|{$period}";
                $statuses = $recorded[$key] ?? [];
                $missingIsAbsent = $statuses !== [] && $this->closing->hasClosed($subject->id, $date, $period, $this->now);
                $expected = array_fill_keys($this->expected->on($subject, $date, $period, $away), true);

                foreach ($studentIds as $studentId) {
                    $cells[$studentId][$key] = $statuses[$studentId] ?? match (true) {
                        ! isset($expected[$studentId]) => self::CELL_OFF,
                        $missingIsAbsent => self::CELL_MISSING,
                        default => AttendanceStatus::UNRECORDED,
                    };
                }
            }
        }

        return ['days' => $result, 'cells' => $cells];
    }

    // ---------- クラスの表（分析のクラスの詳細） ----------

    /**
     * あるクラスの、これまでに授業があった日（新しい日から順。'Y-m-d'）
     *   このクラスの生徒が受けている、その年度の授業（AttendanceStats::forClass() と同じ授業）について
     *     ・時間割どおりに、このクラスが受ける時限がある日（祝日・休校・振替・変則授業・クラスの授業変更を反映）
     *     ・このクラスの生徒に、出欠の記録がある日（手動で記録しただけの日も）
     *     ・ほかのクラスの生徒にだけ記録がある日でも、このクラスの生徒を欠席に数えるコマがある日（showsForClass()）
     *   クラスの年度の初めから今日まで（今日の分も含む。年度が終わっていれば、年度の終わりまで）
     *   $from・$to を渡すと、その期間の分だけ（例：表示している週。年度の初め〜今日の外の日は入らない）
     *
     * @return list<string>
     */
    public function classLessonDays(SchoolClass $class, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $range = $this->yearRange($class->academicYear);
        if ($range === null) {
            return [];
        }
        [$yearFrom, $yearTo] = $range;
        $from = $from === null ? $yearFrom : $yearFrom->max(CarbonImmutable::instance($from)->startOfDay());
        $to = $to === null ? $yearTo : $yearTo->min(CarbonImmutable::instance($to)->startOfDay());
        if ($to->lt($from)) {
            return [];
        }
        $studentIds = $this->expected->studentIdsOf($class);
        $subjects = $this->expected->subjectsOf($class, $studentIds);
        if ($subjects->isEmpty()) {
            return [];
        }

        $days = [];
        foreach ($subjects as $subject) {
            $this->expected->useClassesOn($subject);
            for ($date = $to; $date->gte($from); $date = $date->subDay()) {
                $this->expected->useClassesOn($subject, $date->toDateString());
                if ($this->expected->classPeriodsOn($subject, $class->id, $date) !== []) {
                    $days[$date->toDateString()] = true;
                }
            }
        }

        // このクラスの生徒に、出欠の記録がある日（索引 student_id, subject_id, date, period の先頭で探す）
        Attendance::query()
            ->whereIn('student_id', $studentIds)
            ->whereIn('subject_id', $subjects->modelKeys())
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->distinct()
            ->pluck('date')
            ->each(static function (mixed $date) use (&$days): void {
                $days[substr($date instanceof CarbonInterface ? $date->toDateString() : (is_scalar($date) ? (string) $date : ''), 0, 10)] = true;
            });

        // 記録がほかのクラスの生徒にだけあるコマ（あとから時間割の曜日を変えた、全員が欠席だった日など。classLessonCells() と同じ条件）
        $this->closing->preload(array_values($subjects->map(static fn (Subject $subject): int => $subject->id)->all()), $from, $to);
        $byId = $subjects->keyBy('id');
        foreach (Attendance::query()
            ->toBase()
            ->whereIn('subject_id', $subjects->modelKeys())
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->distinct()
            ->get(['subject_id', 'date', 'period']) as $held) {
            $day = substr(is_scalar($held->date) ? (string) $held->date : '', 0, 10);
            $subject = $byId->get(is_numeric($held->subject_id) ? (int) $held->subject_id : 0);
            if ($subject !== null && ! isset($days[$day]) && $this->expectsClass($subject, CarbonImmutable::parse($day), is_numeric($held->period) ? (int) $held->period : 0, $studentIds)) {
                $days[$day] = true;
            }
        }

        $days = array_map('strval', array_keys($days));
        rsort($days);

        return $days;
    }

    /**
     * クラスの「これまでの出席」の表：決めた日の、コマ（時限）ごとの生徒の出欠
     *   授業ごとの出欠（lessonCells()。授業の詳細の表・出席率と同じ決め方）を、このクラスの生徒の分だけ1つの表にまとめる
     *   コマ … このクラスが受ける時限（ExpectedStudents::classPeriodsOn()）と、このクラスの生徒に記録がある時限と、
     *          ほかのクラスの生徒にだけ記録があって、このクラスの生徒を欠席に数えるコマ（showsForClass()。担任のクラスの表と同じ）
     *   同じコマに2つ以上の授業がある（選択授業など）ときは、生徒ごとに、その生徒が受ける授業の出欠を使う
     *     （2つ以上の授業に出欠があれば、記録がある > 欠席（記録なし）> 未記録 > 受けない の順に強いほう。cellRank()）
     *   どの授業も受けない生徒のセルは CELL_OFF
     *   見出しに出すため、コマごとに、そのコマにあった授業の名前も返す
     *
     * @param  list<string>  $days  classLessonDays() の一部（'Y-m-d'。返す days も、この順に並ぶ）
     * @return array{days: list<array{date: CarbonImmutable, periods: list<int>, subjects: array<int, list<string>>}>, cells: array<int, array<string, string>>}
     *                                                                                                                                                           subjects … 時限 => その時限の授業の名前 ／ cells … 生徒ID => 「日付|時限」 => 出欠
     */
    public function classLessonCells(SchoolClass $class, array $days): array
    {
        if ($days === [] || $this->yearRange($class->academicYear) === null) {
            return ['days' => [], 'cells' => []];
        }
        $studentIds = $this->expected->studentIdsOf($class);
        $cells = array_fill_keys($studentIds, []);
        /** @var array<string, list<string>> $names 「日付|時限」 => そのコマの授業の名前 */
        $names = [];

        foreach ($this->expected->subjectsOf($class, $studentIds) as $subject) {
            $lessons = $this->lessonCells($subject, $days);
            foreach ($lessons['days'] as $day) {
                $this->expected->useClassesOn($subject, $day['date']->toDateString());
                $planned = $subject->periodsOn($day['date']);
                $classPeriods = $this->expected->classPeriodsOn($subject, $class->id, $day['date']);
                foreach ($day['periods'] as $period) {
                    $key = $day['date']->toDateString().'|'.$period;
                    // このクラスの生徒の分（この授業の受講生だけ。受講生でない生徒のセルは、ほかの授業か CELL_OFF）
                    $own = [];
                    foreach ($studentIds as $studentId) {
                        if (isset($lessons['cells'][$studentId][$key])) {
                            $own[$studentId] = $lessons['cells'][$studentId][$key];
                        }
                    }
                    // このクラスの授業ではないコマ（ほかのクラスだけの時限）は出さない。ただし、このクラスの生徒に記録があるか、欠席に数えるなら出す
                    if (! in_array($period, $classPeriods, true) && ! self::showsForClass($own, in_array($period, $planned, true))) {
                        continue;
                    }

                    $names[$key][] = $subject->name;
                    foreach ($own as $studentId => $cell) {
                        $current = $cells[$studentId][$key] ?? null;
                        if ($current === null || self::cellRank($cell) > self::cellRank($current)) {
                            $cells[$studentId][$key] = $cell;
                        }
                    }
                }
            }
        }

        // 日ごとに、コマのある時限をまとめる（コマがない日は出さない）。どの授業も受けない生徒のセルは CELL_OFF
        $result = [];
        foreach ($days as $day) {
            $periods = [];
            $subjects = [];
            foreach ($names as $key => $subjectNames) {
                if (str_starts_with($key, "{$day}|")) {
                    $period = (int) substr($key, 11);
                    $periods[] = $period;
                    $subjects[$period] = $subjectNames;
                    foreach ($studentIds as $studentId) {
                        $cells[$studentId][$key] ??= self::CELL_OFF;
                    }
                }
            }
            if ($periods === []) {
                continue;
            }
            sort($periods);
            ksort($subjects);
            $result[] = ['date' => CarbonImmutable::parse($day), 'periods' => $periods, 'subjects' => $subjects];
        }

        return ['days' => $result, 'cells' => $cells];
    }

    /**
     * これまでの出席を調べる期間（授業の年度の初め 〜 今日。まだ始まっていない年度なら null）
     *   1年分の休校・振替・授業変更もまとめて読んでおく（日ごとに SQL を出さないため）
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function historyRange(Subject $subject): ?array
    {
        $range = $this->yearRange($subject->academicYear);
        if ($range === null) {
            return null;
        }
        $subject->loadMissing(['schedules', 'pastSchedules']);

        return $range;
    }

    /**
     * 年度の初め 〜 今日（年度が終わっていれば、年度の終わり）。まだ始まっていない年度・年度がなければ null
     *   1年分の休校・振替・授業変更もまとめて読んでおく（日ごとに SQL を出さないため。同じ期間なら2回目からは読まない）
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function yearRange(?AcademicYear $year): ?array
    {
        if ($year === null) {
            return null;
        }
        $from = CarbonImmutable::instance($year->start_date)->startOfDay();
        $to = $this->now->startOfDay()->min($year->end_date)->startOfDay();
        if ($to->lt($from)) {
            return null;
        }
        $this->calendar->preload($from, $to);

        return [$from, $to];
    }

    /**
     * このクラスが時間割どおりに受ける時限ではないコマを、クラスの「これまでの出席」の表に出すか
     *   ・このクラスの生徒に、出欠の記録がある
     *   ・記録はないが、欠席に数えている（出席率に入っているのに、表に出ないことがないように）
     *   ・いまの時間割にない時限で、このクラスの生徒が受けるはずだった（あとから時間割の曜日や時限を変えた）
     *
     * @param  array<int, string>  $cells  このクラスの生徒ID => 出欠（lessonCells()）
     */
    private static function showsForClass(array $cells, bool $planned): bool
    {
        $rank = $cells === [] ? 0 : max(array_map(self::cellRank(...), $cells));

        return $rank >= self::cellRank(self::CELL_MISSING) || (! $planned && $rank > self::cellRank(self::CELL_OFF));
    }

    /**
     * 記録があるコマを、このクラスの生徒が受けるはずだったか（showsForClass() の、記録がないときの条件と同じ。日を先に決めるときに使う）
     *
     * @param  list<int>  $studentIds  ExpectedStudents::studentIdsOf()
     */
    private function expectsClass(Subject $subject, CarbonImmutable $date, int $period, array $studentIds): bool
    {
        $this->expected->useClassesOn($subject, $date->toDateString());
        if (in_array($period, $subject->periodsOn($date), true) && ! $this->closing->hasClosed($subject->id, $date, $period, $this->now)) {
            return false; // まだ受付中（記録がない生徒を、欠席に数えない）
        }
        $away = StudentLeave::periodsFor($studentIds, $date, $date);

        return array_intersect($this->expected->on($subject, $date, $period, $away), $studentIds) !== [];
    }

    // 1つのコマに2つ以上の授業の出欠があるときの強さ（大きいほうを使う。classLessonCells()）
    private static function cellRank(string $cell): int
    {
        return match ($cell) {
            self::CELL_OFF => 0,
            AttendanceStatus::UNRECORDED => 1,
            self::CELL_MISSING => 2,
            default => self::RANK_RECORDED, // 記録がある（present・late・excused・absent）
        };
    }

    /** @return list<string> 出欠の記録がある日（'Y-m-d'） */
    private function recordedDays(Subject $subject, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(Attendance::query()
            ->where('subject_id', $subject->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->distinct()
            ->pluck('date')
            ->map(static fn (mixed $date): string => substr($date instanceof CarbonInterface ? $date->toDateString() : (is_scalar($date) ? (string) $date : ''), 0, 10))
            ->unique()
            ->all());
    }
}
