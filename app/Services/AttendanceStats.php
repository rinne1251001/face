<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

// 出席率の集計（教師の「分析」の画面と、授業の詳細で使う）
//
// 数え方（学校のルールに合わせるときは、このクラスだけ直せばよい）
//   ・数えるのは「授業が行われたコマ」だけ。出欠の記録が1件以上あるコマを、行われたコマとみなす
//     （祝日・休講のコマや、まだ出欠を取っていないコマを、全員欠席として数えないため）
//   ・行われたコマで、受けるはずの生徒に記録がなければ「欠席」として数える（顔認証をしなかった人は欠席）
//     ただし、受付がまだ終わっていないコマ（今日のこれからの授業）は、記録がある生徒だけを数える
//     （受付の時間は CheckinWindow と、そのコマの出席URLの受付時間。どちらも終わったら「受付が終わった」。LessonClosing）
//     （顔認証の受付では、来た生徒の分しか記録が作られないため）
//     受けるはずの生徒 ＝ 授業の受講生（クラスの授業変更で、そのコマを受けないクラスの生徒は除く。クラス未定の生徒は含める）
//                        その日に休学中・退学済みの生徒も除く（StudentLeave。記録があれば、その記録は数える）
//                        受講を始める前・やめたあとのコマも除く（受講の期間。TakingPeriod。記録があれば、その記録は数える）
//                        クラスは、その日のクラス（年度の途中で替えた生徒は、替える前の日なら前のクラス。PastClass）
//   ・出席率 ＝（出席 ＋ 遅刻）÷（コマ数 − 公欠）。公欠は、出席にも欠席にも数えない
//
// メモリを使いすぎないように（年度の後半ほど記録が増えるので）
//   ・出欠の記録は、モデルにせず素の行として、コマ（日付・時限）の順に1行ずつ読む（toBase()->cursor()）
//   ・1コマずつではなく「1人 × 1授業 × 月 × 曜日 × 時限」（今日の分は別）ごとに、状態ごとのコマ数を数える（AttendanceRecord）
//     画面で使うのは、生徒・授業・月・曜日・時限ごとの出席率と、今日の出欠の数だけなので、これで足りる
//   ・受講生のクラスは、モデルを読み込まずに SQL 1本で求める（記録がない生徒を欠席に数えるため）
//   ・終わった月の集計は取っておき、次からは使う（AttendanceMonthStats）。画面を開くたびに読むのは、ふつう今月の記録だけ
//     取ってある集計が使えない月（はじめて・前の月の出欠や受講生を変えた）があれば、いちばん古いその月から数え直す
//
// 判定に使う「いま」（今日まで・今日の分・受付が終わったコマか）は、この集計で1回だけ取って覚えておく（now()）
//   授業ごとに集計しても、同じ画面の中では同じ時刻で数える（授業によって「今日」や「受付が終わったか」が食い違わないように）
//   同じ画面で「今日」を使うコントローラも、$stats->now() を使ってそろえる
class AttendanceStats
{
    // 目立たせる基準：出席率がこれより低い（%）
    public const LOW_RATE = 70;

    // 目立たせる基準：前の月よりこれ以上下がった（ポイント）
    public const DROP = 10;

    // 数える状態（AttendanceStatus の値と同じ。AttendanceRecord のプロパティ名にもなっている）
    private const STATUSES = ['present', 'late', 'excused', 'absent'];

    // これまでの出席の表（lessonCells()）で、記録がないセル
    //   CELL_MISSING … 受けるはずの生徒で、出欠を取って受付が終わったコマ（欠席として数える）
    //   CELL_OFF     … そのコマを受けない生徒（受講を始める前・やめたあと・休学中・退学済み・授業変更で受けないクラス）
    //   まだ出欠を取っていないコマは AttendanceStatus::UNRECORDED
    public const CELL_MISSING = 'missing';

    public const CELL_OFF = 'off';

    // クラスのこれまでの出席（classLessonCells()）で、記録があるセルの強さ（cellRank()。いちばん強い）
    private const RANK_RECORDED = 3;

    /** @var array<int, array{records: Collection<int, AttendanceRecord>, lessons: int}> 授業ID => その授業の集計（同じ画面の中で何度も計算しないように覚えておく） */
    private array $cache = [];

    /** @var array<int, array{class_of: array<int, int|null>, past: array<int, list<array{0: int, 1: string, 2: string}>>, taking: array<int, list<array{0: string, 1: string}>>}> 授業ID => studentClasses()（同じ画面の中で何度も読まないように覚えておく） */
    private array $members = [];

    private ?CarbonImmutable $now = null; // この集計で使う「いま」（最初に now() を呼んだときに1回だけ取る）

    public function __construct(
        private SchoolCalendar $calendar,
        private ClockInterface $clock, // いまの時刻（テストでは、固定した時計を結びつけられる）
        private LessonClosing $closing, // コマの受付が終わったか（出席URLの受付時間も見る）
        private AttendanceMonthStats $monthStats, // 終わった月の集計（取っておいて、次から使う）
    ) {}

    // この集計で使う「いま」（最初に呼んだときに1回だけ時計から取り、あとは同じ時刻を返す）
    public function now(): CarbonImmutable
    {
        return $this->now ??= CarbonImmutable::instance($this->clock->now());
    }

    // ---------- 出欠を集める ----------

    // ある授業の出欠（その授業の年度の初めから、今日まで）
    /** @return Collection<int, AttendanceRecord> */
    public function forSubject(Subject $subject): Collection
    {
        return $this->built($subject)['records'];
    }

    // ある授業で、出欠を取ったコマ（日付・時限）の数（その授業の年度の初めから、今日まで）
    public function lessonsHeld(Subject $subject): int
    {
        return $this->built($subject)['lessons'];
    }

    // あるクラスの生徒の出欠（そのクラスの年度の、すべての授業）
    /** @return Collection<int, AttendanceRecord> */
    public function forClass(SchoolClass $class): Collection
    {
        $studentIds = $this->classStudentIds($class);

        return $this->forSubjects($this->classSubjects($class, $studentIds))->whereIn('student_id', $studentIds)->values();
    }

    // ある生徒の出欠（その年度の、受けているすべての授業）
    /** @return Collection<int, AttendanceRecord> */
    public function forStudent(Student $student, AcademicYear $year): Collection
    {
        $subjects = $student->takenSubjects()->where('subjects.academic_year_id', $year->id)->get()->unique('id'); // 途中でやめた授業の、受けていた間の分も数える

        return $this->forSubjects($subjects)->where('student_id', $student->id)->values();
    }

    // いくつかの授業の出欠をまとめたもの
    /**
     * @param  iterable<Subject>  $subjects
     * @return Collection<int, AttendanceRecord>
     */
    public function forSubjects(iterable $subjects): Collection
    {
        $all = [];
        foreach ($subjects as $subject) {
            foreach ($this->forSubject($subject) as $record) {
                $all[] = $record;
            }
        }

        return collect($all);
    }

    /**
     * 集計の行をコレクションにする（まだ始まっていない年度などで、行がないときも同じ型にするため）
     *
     * @param  list<AttendanceRecord>  $records
     * @return Collection<int, AttendanceRecord>
     */
    private static function recordsOf(array $records): Collection
    {
        return collect($records);
    }

    /** @return array{records: Collection<int, AttendanceRecord>, lessons: int} */
    private function built(Subject $subject): array
    {
        return $this->cache[$subject->id] ??= $this->build($subject);
    }

    // 1つの授業の出欠を数える
    /** @return array{records: Collection<int, AttendanceRecord>, lessons: int} */
    private function build(Subject $subject): array
    {
        $range = $this->yearRange($subject->academicYear);
        if ($range === null) {
            return ['records' => self::recordsOf([]), 'lessons' => 0]; // まだ始まっていない年度（年度がない授業も）
        }
        [$from, $to] = $range; // 年度の初め 〜 今日（年度が終わっていれば、年度の終わりまで）
        $now = $this->now();

        // 受講生（途中でやめた生徒も）と、そのクラス（この授業の年度の在籍）・受講の期間。classIdsOn() もこれを使う（受講生と在籍のモデルは読み込まない）
        ['class_of' => $classOf, 'past' => $past, 'taking' => $taking] = $this->studentClasses($subject);
        self::useClassesOn($subject, $classOf, $past);
        // 受講生の休学・退学の期間（1年分をまとめて読む。生徒ID => [[初日, 最終日], ...]）
        $away = StudentLeave::periodsFor(array_keys($classOf), $from, $to);

        // 終わった月で、取ってある集計が使える分は、それを使う。使えない月があれば、いちばん古いその月の初めから数える
        $closed = [];
        for ($month = $from->startOfMonth(); $month->lte($to) && $month->format('Y-m') < $this->monthStats->openMonth(); $month = $month->addMonth()) {
            $closed[] = $month->format('Y-m');
        }
        $signatures = $this->monthStats->signatures($classOf, $past, $taking, $away, $closed);
        $saved = $this->monthStats->load($subject->id, $signatures);
        $records = [];
        $lessonsByMonth = []; // 月 => 出欠を取ったコマの数
        $recount = null; // 数え直す最初の月
        foreach ($closed as $month) {
            $rows = $saved[$month]['rows'] ?? null;
            if ($rows === null) {
                $recount = $month;
                break;
            }
            $lessonsByMonth[$month] = $saved[$month]['lessons'];
            foreach ($rows as [$studentId, $weekday, $period, $present, $late, $excused, $absent]) {
                $records[] = new AttendanceRecord($studentId, $subject->id, null, $month, $weekday, $period, $present, $late, $excused, $absent);
            }
        }
        $first = CarbonImmutable::parse(($recount ?? $this->monthStats->openMonth()).'-01', $from->getTimezone());
        $from = $first->greaterThan($from) ? $first : $from;
        if ($from->greaterThan($to)) {
            return ['records' => self::recordsOf($records), 'lessons' => array_sum($lessonsByMonth)]; // 終わった年度で、全部取ってある
        }

        // 数える期間の、休校・振替・授業変更と、出席URLの受付時間をまとめて読む（コマごとに SQL を出さないため）
        $this->calendar->preload($from, $to);
        $this->closing->preload([$subject->id], $from, $to);
        $subject->loadMissing('schedules');

        $today = $now->toDateString();
        /** @var array<string, array{student_id: int, date: string|null, month: string, weekday: int, period: int, present: int, late: int, excused: int, absent: int}> $tally */
        $tally = [];

        // 1コマ分の記録（生徒ID => 状態）を数える。受付が終わったコマなら、記録がない受講生を欠席に数える
        $count = function (string $day, int $period, array $statuses) use (&$tally, &$lessonsByMonth, $subject, $classOf, $past, $taking, $away, $today, $now): void {
            $date = Carbon::parse($day);
            $month = $date->format('Y-m');
            $weekday = $date->dayOfWeekIso;
            $todayDate = $day === $today ? $day : null;

            if ($this->closing->hasClosed($subject->id, $date, $period, $now)) {
                foreach ($this->expectedStudentIds($subject, $date, $period, self::useClassesOn($subject, $classOf, $past, $day), $taking, $away) as $studentId) {
                    $statuses[$studentId] ??= 'absent'; // 記録がなければ欠席
                }
            }
            foreach ($statuses as $studentId => $status) {
                $key = "{$studentId}|{$month}|{$weekday}|{$period}|{$todayDate}";
                $tally[$key] ??= [
                    'student_id' => $studentId,
                    'date' => $todayDate,
                    'month' => $month,
                    'weekday' => $weekday,
                    'period' => $period,
                    'present' => 0,
                    'late' => 0,
                    'excused' => 0,
                    'absent' => 0,
                ];
                $tally[$key][in_array($status, self::STATUSES, true) ? $status : 'absent']++;
            }
            $lessonsByMonth[$month] = ($lessonsByMonth[$month] ?? 0) + 1;
        };

        // 記録されている出欠を、コマ（日付・時限）の順に1行ずつ読む。記録が1件でもあるコマ ＝ 行われたコマ
        //   索引 attendances (subject_id, date, period) の順に読むので、並べ替えはいらない
        $currentKey = null;
        $currentDay = '';
        $currentPeriod = 0;
        /** @var array<int, string> $statuses 生徒ID => 状態の値（present など） */
        $statuses = [];
        $rows = Attendance::query()
            ->toBase()
            ->select(['student_id', 'date', 'period', 'status'])
            ->where('subject_id', $subject->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')
            ->orderBy('period')
            ->cursor();
        foreach ($rows as $row) {
            $day = substr(is_scalar($row->date) ? (string) $row->date : '', 0, 10);
            $period = is_numeric($row->period) ? (int) $row->period : 0;
            $key = "{$day}|{$period}";
            if ($key !== $currentKey) {
                if ($currentKey !== null) {
                    $count($currentDay, $currentPeriod, $statuses);
                }
                [$currentKey, $currentDay, $currentPeriod, $statuses] = [$key, $day, $period, []];
            }
            $statuses[is_numeric($row->student_id) ? (int) $row->student_id : 0] = is_scalar($row->status) ? (string) $row->status : '';
        }
        if ($currentKey !== null) {
            $count($currentDay, $currentPeriod, $statuses);
        }

        $byMonth = [];
        foreach ($tally as $row) {
            $byMonth[$row['month']][] = [$row['student_id'], $row['weekday'], $row['period'], $row['present'], $row['late'], $row['excused'], $row['absent']];
            $records[] = new AttendanceRecord(
                student_id: $row['student_id'],
                subject_id: $subject->id,
                date: $row['date'],
                month: $row['month'],
                weekday: $row['weekday'],
                period: $row['period'],
                present: $row['present'],
                late: $row['late'],
                excused: $row['excused'],
                absent: $row['absent'],
            );
        }

        // 数え直した、終わった月の集計を取っておく（保存に失敗しても、画面は出す。次に開いたときに数え直すだけ）
        foreach ($closed as $month) {
            if ($recount !== null && $month >= $recount && ! isset($saved[$month]['rows'])) {
                rescue(fn () => $this->monthStats->save(
                    $subject->id, $month, $signatures[$month], $saved[$month]['revision'] ?? null, $byMonth[$month] ?? [], $lessonsByMonth[$month] ?? 0,
                ));
            }
        }

        return ['records' => self::recordsOf($records), 'lessons' => array_sum($lessonsByMonth)];
    }

    // ---------- これまでの出席（授業の詳細の表） ----------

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

        ['class_of' => $classOf, 'past' => $past] = $this->studentClasses($subject);
        self::useClassesOn($subject, $classOf, $past);
        $days = array_fill_keys($this->recordedDays($subject, $from, $to), true);
        for ($date = $to; $date->gte($from); $date = $date->subDay()) {
            self::useClassesOn($subject, $classOf, $past, $date->toDateString());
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
     *   出欠の決め方は、出席率の数え方（build()）と同じ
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
        $now = $this->now();
        $this->closing->preload([$subject->id], $from, $to); // 出席URLの受付時間（受付が終わったかの判定に使う）

        // 受講生と、そのクラス・受講の期間・休学と退学の期間（build() と同じ）
        ['class_of' => $classOf, 'past' => $past, 'taking' => $taking] = $this->studentClasses($subject);
        self::useClassesOn($subject, $classOf, $past);
        $away = StudentLeave::periodsFor(array_keys($classOf), $from, $to);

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
        $cells = array_fill_keys(array_keys($classOf), []);
        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day);
            $classesOn = self::useClassesOn($subject, $classOf, $past, $day);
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
                $missingIsAbsent = $statuses !== [] && $this->closing->hasClosed($subject->id, $date, $period, $now);
                $expected = array_fill_keys($this->expectedStudentIds($subject, $date, $period, $classesOn, $taking, $away), true);

                foreach (array_keys($classOf) as $studentId) {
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

    // ---------- クラスのこれまでの出席（分析のクラスの詳細の表） ----------

    /**
     * あるクラスの、これまでに授業があった日（新しい日から順。'Y-m-d'）
     *   このクラスの生徒が受けている、その年度の授業（forClass() と同じ授業）について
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
        $studentIds = $this->classStudentIds($class);
        $subjects = $this->classSubjects($class, $studentIds);
        if ($subjects->isEmpty()) {
            return [];
        }

        $days = [];
        foreach ($subjects as $subject) {
            ['class_of' => $classOf, 'past' => $past] = $this->studentClasses($subject);
            self::useClassesOn($subject, $classOf, $past);
            for ($date = $to; $date->gte($from); $date = $date->subDay()) {
                self::useClassesOn($subject, $classOf, $past, $date->toDateString());
                if ($this->classPeriodsOn($subject, $class->id, $date) !== []) {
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
     *   コマ … このクラスが受ける時限（classPeriodsOn()）と、このクラスの生徒に記録がある時限と、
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
        $studentIds = $this->classStudentIds($class);
        $cells = array_fill_keys($studentIds, []);
        /** @var array<string, list<string>> $names 「日付|時限」 => そのコマの授業の名前 */
        $names = [];

        foreach ($this->classSubjects($class, $studentIds) as $subject) {
            $lessons = $this->lessonCells($subject, $days);
            ['class_of' => $classOf, 'past' => $past] = $this->studentClasses($subject);
            foreach ($lessons['days'] as $day) {
                self::useClassesOn($subject, $classOf, $past, $day['date']->toDateString());
                $planned = $subject->periodsOn($day['date']);
                $classPeriods = $this->classPeriodsOn($subject, $class->id, $day['date']);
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
        $subject->loadMissing('schedules');

        return $range;
    }

    /**
     * 年度の初め 〜 今日（年度が終わっていれば、年度の終わり）。まだ始まっていない年度・年度がなければ null
     *   1年分の休校・振替・授業変更もまとめて読んでおく（日ごとに SQL を出さないため。同じ期間なら2回目からは読まない）
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function yearRange(?AcademicYear $year): ?array
    {
        if ($year === null) {
            return null;
        }
        $from = CarbonImmutable::instance($year->start_date)->startOfDay();
        $to = $this->now()->startOfDay()->min($year->end_date)->startOfDay();
        if ($to->lt($from)) {
            return null;
        }
        $this->calendar->preload($from, $to);

        return [$from, $to];
    }

    /** @return list<int> このクラスに在籍している生徒の ID */
    private function classStudentIds(SchoolClass $class): array
    {
        return array_values($class->enrollments()->pluck('student_id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all());
    }

    /**
     * このクラスの生徒が受けている、その年度の授業（名前の順。途中で受講をやめた授業も、受けていた間の出欠があるので入れる）
     *   年度と時間割も読んでおく（授業ごとに SQL を出さないため）
     *
     * @param  list<int>  $studentIds  classStudentIds()
     * @return EloquentCollection<int, Subject>
     */
    private function classSubjects(SchoolClass $class, array $studentIds): EloquentCollection
    {
        return Subject::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->whereHas('everStudents', static fn ($q) => $q->whereIn('students.id', $studentIds))
            ->with(['academicYear', 'schedules'])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * 受講生のクラスを、授業に覚えさせる（Subject::periodsOn()・classIdsOn() が、受講生と在籍を読み込まないように）
     *   はじめに日付なしで1回呼び、日ごとに数えるときは、その日のクラスにして呼び直す（年度の途中でクラスを替えた生徒がいなければ、どの日も同じ）
     *
     * @param  array<int, int|null>  $classOf  生徒ID => いまのクラスID
     * @param  array<int, list<array{0: int, 1: string, 2: string}>>  $past  生徒ID => 前のクラスと期間（PastClass::ofStudents()）
     * @return array<int, int|null> 生徒ID => その日のクラスID
     */
    private static function useClassesOn(Subject $subject, array $classOf, array $past, ?string $day = null): array
    {
        if ($day !== null && $past === []) {
            return $classOf; // もう覚えさせてある
        }
        $classes = $day === null ? $classOf : PastClass::classesOn($classOf, $past, $day);
        $subject->useClassIds(array_values(array_filter($classes, static fn (?int $id): bool => $id !== null)));

        return $classes;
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
     * @param  list<int>  $studentIds  classStudentIds()
     */
    private function expectsClass(Subject $subject, CarbonImmutable $date, int $period, array $studentIds): bool
    {
        ['class_of' => $classOf, 'past' => $past, 'taking' => $taking] = $this->studentClasses($subject);
        $classes = self::useClassesOn($subject, $classOf, $past, $date->toDateString());
        if (in_array($period, $subject->periodsOn($date), true) && ! $this->closing->hasClosed($subject->id, $date, $period, $this->now())) {
            return false; // まだ受付中（記録がない生徒を、欠席に数えない）
        }
        $away = StudentLeave::periodsFor($studentIds, $date, $date);

        return array_intersect($this->expectedStudentIds($subject, $date, $period, $classes, $taking, $away), $studentIds) !== [];
    }

    /**
     * ある日に、このクラスが受けるこの授業の時限（Subject::periodsOn() のうち、このクラスの授業変更でやめた時限は除く）
     *   受けるかの判定は、出席一覧の表・受付と同じ LessonRoster::classTakes()
     *
     * @return list<int>
     */
    private function classPeriodsOn(Subject $subject, int $classId, CarbonInterface $date): array
    {
        return array_values(array_filter(
            $subject->periodsOn($date),
            static fn (int $period): bool => LessonRoster::classTakes($classId, $subject->classIdsOn($date, $period)),
        ));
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

    /**
     * 受講生（途中で受講をやめた生徒も）と、この授業の年度のクラス（クラスが未定なら null）・受講の期間。SQL 2本で求める
     *   授業の年度に在籍している受講生だけ（出席一覧の表・受付と同じ。LessonRoster）
     *
     * @return array{class_of: array<int, int|null>, past: array<int, list<array{0: int, 1: string, 2: string}>>, taking: array<int, list<array{0: string, 1: string}>>}
     *                                                                                                                                                                   生徒ID => いまのクラスID ／ 生徒ID => 前のクラスと期間（PastClass。替えた生徒だけ） ／ 生徒ID => 受講の期間（TakingPeriod）
     */
    private function studentClasses(Subject $subject): array
    {
        return $this->members[$subject->id] ??= $this->readStudentClasses($subject);
    }

    /** @return array{class_of: array<int, int|null>, past: array<int, list<array{0: int, 1: string, 2: string}>>, taking: array<int, list<array{0: string, 1: string}>>} studentClasses() */
    private function readStudentClasses(Subject $subject): array
    {
        $classOf = [];
        $taking = [];
        DB::table('student_subject')
            ->join('enrollments', static fn (JoinClause $join): JoinClause => $join
                ->on('enrollments.student_id', '=', 'student_subject.student_id')
                ->where('enrollments.academic_year_id', '=', $subject->academic_year_id))
            ->where('student_subject.subject_id', $subject->id)
            ->orderBy('student_subject.student_id')
            ->orderBy('student_subject.starts_on')
            ->get(['student_subject.student_id', 'student_subject.starts_on', 'student_subject.ends_on', 'enrollments.school_class_id'])
            ->each(static function (object $row) use (&$classOf, &$taking): void {
                $studentId = is_numeric($row->student_id) ? (int) $row->student_id : 0;
                $classOf[$studentId] = is_numeric($row->school_class_id) ? (int) $row->school_class_id : null;
                $taking[$studentId][] = TakingPeriod::of($row);
            });

        return ['class_of' => $classOf, 'past' => PastClass::ofStudents(array_keys($classOf), $subject->academic_year_id), 'taking' => $taking];
    }

    // そのコマを受けるはずの生徒（出席一覧の画面と同じ考え方）
    //   ・クラスの授業変更で、そのコマを受けないクラスの生徒は除く
    //   ・その日に予定の授業がない（手動で記録しただけの）コマは、受講生全員
    //   ・クラス未定の生徒は、どのコマでも受けるものとする
    //   ・その日に休学中・退学済みの生徒は除く
    //   ・受講を始める前・やめたあとの日の生徒は除く（TakingPeriod）
    //   クラスの条件は、出席一覧の表・受付と同じ LessonRoster::classTakes()（授業の年度に在籍していない生徒は、$classOf に入っていない）
    /**
     * @param  array<int, int|null>  $classOf  生徒ID => その日のクラスID（useClassesOn()）
     * @param  array<int, list<array{0: string, 1: string}>>  $taking  生徒ID => 受講の期間（studentClasses()）
     * @param  array<int, list<array{0: string, 1: string|null}>>  $away  生徒ID => 休学・退学の期間（StudentLeave::periodsFor()）
     * @return list<int>
     */
    private function expectedStudentIds(Subject $subject, CarbonInterface $date, int $period, array $classOf, array $taking, array $away): array
    {
        $classIds = $subject->periodsOn($date) !== [] ? $subject->classIdsOn($date, $period) : [];
        $day = $date->toDateString();

        $ids = [];
        foreach ($classOf as $studentId => $classId) {
            if (! TakingPeriod::covers($taking[$studentId] ?? [], $day)) {
                continue;
            }
            if (isset($away[$studentId]) && StudentLeave::covers($away[$studentId], $day)) {
                continue;
            }
            if (LessonRoster::classTakes($classId, $classIds)) {
                $ids[] = $studentId;
            }
        }

        return $ids;
    }

    // ---------- 数える ----------

    // 出席・遅刻・公欠・欠席の数と、出席率（%。数えるコマがなければ null）
    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @return array{present: int, late: int, excused: int, absent: int, total: int, rate: int|null}
     */
    public static function summarize(Collection $records): array
    {
        $counts = ['present' => 0, 'late' => 0, 'excused' => 0, 'absent' => 0];
        foreach ($records as $record) {
            $counts['present'] += $record->present;
            $counts['late'] += $record->late;
            $counts['excused'] += $record->excused;
            $counts['absent'] += $record->absent;
        }

        $total = array_sum($counts);
        $base = $total - $counts['excused']; // 公欠は分母から外す

        return $counts + [
            'total' => $total,
            'rate' => $base > 0 ? (int) round(($counts['present'] + $counts['late']) / $base * 100) : null,
        ];
    }

    // 出席率だけ（%。数えるコマがなければ null）
    /** @param  Collection<int, AttendanceRecord>  $records */
    public static function rate(Collection $records): ?int
    {
        return self::summarize($records)['rate'];
    }

    // 項目ごとの出席率（例：'month' なら ['2026-09' => 57, '2026-10' => 33]）
    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @return array<int|string, int|null>
     */
    public static function ratesBy(Collection $records, string $field): array
    {
        return $records->groupBy($field)->map(fn (Collection $group) => self::rate($group))->all();
    }

    // 目立たせるか：出席率が LOW_RATE% 未満、または前の月より DROP ポイント以上下がった
    public static function isWarning(?int $rate, ?int $previous = null): bool
    {
        if ($rate === null) {
            return false;
        }

        return $rate < self::LOW_RATE || ($previous !== null && $previous - $rate >= self::DROP);
    }

    // 表の1行分：全体と、指定した月ごとの出席率（目立たせるかどうかも付ける）
    // 戻り値：['overall' => ['rate' => 64, 'warning' => true], 'months' => ['2026-11' => ['rate' => 100, 'warning' => false], ...]]
    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  array<string, string>  $months  月 => 画面の表示（monthsSoFar() の戻り値）
     * @return array{overall: array{rate: int|null, warning: bool}, months: array<string, array{rate: int|null, warning: bool}>}
     */
    public static function row(Collection $records, array $months): array
    {
        $byMonth = self::ratesBy($records, 'month');
        $overall = self::rate($records);

        $cells = [];
        foreach (array_keys($months) as $month) {
            $rate = $byMonth[$month] ?? null;
            $cells[$month] = [
                'rate' => $rate,
                'warning' => self::isWarning($rate, $byMonth[self::previousMonth($month)] ?? null),
            ];
        }

        return [
            'overall' => ['rate' => $overall, 'warning' => self::isWarning($overall)],
            'months' => $cells,
        ];
    }

    // ---------- 月 ----------

    // 年度の12か月（'2026-04' => '4月', …, '2027-03' => '3月'）
    /** @return array<string, string> */
    public static function yearMonths(AcademicYear $year): array
    {
        $months = [];
        for ($month = $year->start_date->copy()->startOfMonth(); $month->lte($year->end_date); $month->addMonth()) {
            $months[$month->format('Y-m')] = $month->month.'月';
        }

        return $months;
    }

    // 表に出す月：今月から年度の最初の月まで（新しい順。'2026-11' => '11月', …, '2026-04' => '4月'）
    // 年度が終わっていれば年度の最後の月から、まだ始まっていなければ最初の月だけ
    //   $today … 判定に使う「今日」（集計と同じ時刻にそろえるため、ふつうは $stats->now() を渡す）
    /** @return array<string, string> */
    public static function monthsSoFar(AcademicYear $year, CarbonInterface $today): array
    {
        $last = CarbonImmutable::instance($today)->startOfDay()->min($year->end_date)->max($year->start_date)->format('Y-m');
        $months = array_filter(self::yearMonths($year), fn (string $month) => $month <= $last, ARRAY_FILTER_USE_KEY);

        return array_reverse($months, true); // 新しい月を左に出す（キーの '2026-11' などはそのまま）
    }

    // 前の月（'2026-01' → '2025-12'）
    public static function previousMonth(string $month): string
    {
        return CarbonImmutable::parse("{$month}-01")->subMonth()->format('Y-m');
    }

    /**
     * 出欠の内訳の推移（月の順）：出席率・公欠率・遅刻率・欠席率の折れ線グラフ4本分（クラスの分析の「推移」）
     *   出席率 …（出席 ＋ 遅刻）÷（コマ数 − 公欠）（rate()・monthlyPoints() と同じ）
     *   遅刻率 … 遅刻 ÷（コマ数 − 公欠）（出席率の分母と同じ。出席率の内数）
     *   欠席率 … 100 − 出席率（欠席 ÷（コマ数 − 公欠）。四捨五入しても、出席率と足して 100% になるように）
     *   公欠率 … 公欠 ÷ コマ数（公欠は出席率の分母から外すので、すべてのコマのうちの割合）
     *   記録がない月は、どれも rate が null（点を打たない）。公欠だけの月は、出席率・遅刻率・欠席率が null
     *
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  array<string, string>  $months  yearMonths() の戻り値
     * @return array{present: list<array{label: string, rate: int|null}>, excused: list<array{label: string, rate: int|null}>, late: list<array{label: string, rate: int|null}>, absent: list<array{label: string, rate: int|null}>}
     */
    public static function monthlyTrend(Collection $records, array $months): array
    {
        $byMonth = $records->groupBy('month');

        $trend = ['present' => [], 'excused' => [], 'late' => [], 'absent' => []];
        foreach ($months as $month => $label) {
            $group = $byMonth->get($month);
            $summary = $group === null ? null : self::summarize($group);
            $base = $summary === null ? 0 : $summary['total'] - $summary['excused']; // 出席率の分母（公欠を外したコマ数）
            $present = $summary['rate'] ?? null;

            $trend['present'][] = ['label' => $label, 'rate' => $present];
            $trend['excused'][] = ['label' => $label, 'rate' => $summary !== null && $summary['total'] > 0 ? (int) round($summary['excused'] / $summary['total'] * 100) : null];
            $trend['late'][] = ['label' => $label, 'rate' => $summary !== null && $base > 0 ? (int) round($summary['late'] / $base * 100) : null];
            $trend['absent'][] = ['label' => $label, 'rate' => $present === null ? null : 100 - $present];
        }

        return $trend;
    }

    // 折れ線グラフの点（月の順）。記録がない月は rate が null（点を打たない）
    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  array<string, string>  $months  yearMonths() の戻り値
     * @return list<array{label: string, rate: int|null}>
     */
    public static function monthlyPoints(Collection $records, array $months): array
    {
        $byMonth = self::ratesBy($records, 'month');

        return array_map(
            fn (string $month, string $label) => ['label' => $label, 'rate' => $byMonth[$month] ?? null],
            array_keys($months),
            $months,
        );
    }
}
