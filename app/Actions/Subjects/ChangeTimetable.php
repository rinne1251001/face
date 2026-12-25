<?php

declare(strict_types=1);

namespace App\Actions\Subjects;

use App\Models\AcademicYear;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Psr\Clock\ClockInterface;

/**
 * 授業の毎週の時間割（曜日・時限と、その曜日の「教室と担当教師」の行）を変える（subject_schedules の期間を変える、ただ1つの場所）
 *   過去の日の授業・出席率・登校時間は、その日の時間割で判定する（Subject::scheduleOn()）。変える前の時間割は、行を消さずに ends_on を入れて残す
 *   授業の画面（Admin\SubjectController）が、保存のトランザクションの中で、授業の行をロックしてから呼ぶ（ここでは始めない）
 *
 * いつから変わるか（$since）
 *   ・日付              … その日から新しい時間割（前の日まで、前の時間割）
 *   ・FROM_START        … 年度の最初からこの時間割だったことにする（入力の間違いを直すとき。前の時間割の記録は残さない）
 *   ・null（決めていない）… changeDay()（もう出欠を取り始めていれば今日から、今日の出欠も取っていれば明日から、まだなら年度の最初から）
 *   曜日・時限を変えずに日付だけを変えたら、前の時間割との境目を動かす（前の時間割がなければ、何もしない）
 *   教室・担当教師だけを変えたときは、期間を分けずに、いまの時間割の行を書き換える（出欠の数え方には関係ないため）
 *
 * クラスを替えた期間（ChangeClass）・受講の期間（ChangeTaking）と、同じ考え方
 *
 * @phpstan-type RoomRow array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}
 * @phpstan-type DayRow array{day_of_week: int, period_start: int, period_end: int, rooms: list<RoomRow>}
 */
final readonly class ChangeTimetable
{
    public function __construct(private ClockInterface $clock) {}

    /**
     * @param  list<DayRow>  $days  新しい時間割（SubjectInput::$schedules）
     * @param  string|null  $since  新しい時間割になる日（上の説明を参照）
     */
    public function handle(Subject $subject, array $days, ?string $since = null): void
    {
        $current = $subject->schedules()->get();
        if (self::slotsOf($current) === self::slotsIn($days)) {
            $this->moveStart($subject, $current, $since);
            $this->replaceRooms($current, $days);

            return;
        }

        $since ??= $this->changeDay($subject);
        if ($since === TakingPeriod::FROM_START) {
            self::rows($subject)->delete(); // 教室と担当教師の行は、外部キー制約で一緒に消える
        } else {
            $this->endBefore($subject, $since);
            // すぐ前の時間割が、新しい時間割と同じ（まちがえて変えて、すぐに戻した など）なら、続けていたことにする
            $previous = self::rows($subject)->where('ends_on', self::shift($since, -1))->orderBy('day_of_week')->get();
            if ($days !== [] && self::slotsOf($previous) === self::slotsIn($days)) {
                $previous->each(static fn (SubjectSchedule $row): bool => $row->update(['ends_on' => TakingPeriod::NO_END]));
                $this->replaceRooms($previous, $days);

                return;
            }
        }

        foreach ($days as $day) {
            $subject->schedules()
                ->create([
                    'day_of_week' => $day['day_of_week'],
                    'period_start' => $day['period_start'],
                    'period_end' => $day['period_end'],
                    'starts_on' => $since,
                ])
                ->rooms()
                ->createMany($day['rooms']);
        }
    }

    /**
     * 前の時間割と、いまの時間割になった日（授業の編集画面・詳細に出す）
     *
     * @return array{past: list<array{label: string, starts_on: string, ends_on: string}>, since: string} 古い順。since … 年度の最初からなら FROM_START
     */
    public function historyOf(Subject $subject): array
    {
        $past = [];
        foreach ($subject->pastSchedules->groupBy('ends_on') as $rows) {
            $first = $rows->first();
            if ($first === null) {
                continue; // groupBy() の組は空にならない
            }
            [$start, $end] = TakingPeriod::of($first);
            $past[] = [
                'label' => $rows->sortBy('day_of_week')->map(static fn (SubjectSchedule $row): string => $row->label)->implode('・'),
                'starts_on' => $start,
                'ends_on' => $end,
            ];
        }

        return ['past' => $past, 'since' => $this->currentSince($subject, $subject->schedules)];
    }

    /**
     * 日付を決めないで時間割を変えたとき、いつから変わるか
     *   ・この授業の今日の出欠を、もう取っている … 明日から（今日の分は、前の時間割のまま）
     *   ・きのうまでに、出欠を1件でも取っている  … 今日から
     *   ・まだ取っていない・年度の外（前の年度を直す・次の年度の準備） … 年度の最初から
     */
    public function changeDay(Subject $subject): string
    {
        $today = CarbonImmutable::instance($this->clock->now())->startOfDay();
        $year = $subject->academicYear;
        if ($year === null || $today->lte($year->start_date) || $today->gt($year->end_date)) {
            return TakingPeriod::FROM_START;
        }
        $latest = $subject->attendances()->where('date', '<=', $today->toDateString())->max('date');
        if (! is_string($latest)) {
            return TakingPeriod::FROM_START;
        }

        return substr($latest, 0, 10) === $today->toDateString() ? $this->latestDay($year) : $today->toDateString();
    }

    // 選べる最後の日：明日（年度が終わるなら、年度の終わり）
    //   放課後や休みの日に、次の授業の日から変えられるように、明日まで。それより先の日付にはできない
    //   （画面の「いまの時間割」は、新しい時間割になる。まだ始まっていない時間割が、長い間「いま」として出ないように）
    public function latestDay(AcademicYear $year): string
    {
        return min(CarbonImmutable::instance($this->clock->now())->addDay()->toDateString(), $year->end_date->toDateString());
    }

    /**
     * いまの時間割になった日（年度の最初からなら FROM_START）
     *
     * @param  Collection<int, SubjectSchedule>  $current
     */
    private function currentSince(Subject $subject, Collection $current): string
    {
        $row = $current->first();
        if ($row !== null) {
            return TakingPeriod::of($row)[0];
        }
        $last = $subject->pastSchedules()->max('ends_on'); // いまは毎週の授業がない（前の時間割を使わなくなった次の日から）

        return is_string($last) ? self::shift($last, 1) : TakingPeriod::FROM_START;
    }

    /**
     * 曜日・時限は同じで、いまの時間割になった日だけを変える
     *
     * @param  Collection<int, SubjectSchedule>  $current
     */
    private function moveStart(Subject $subject, Collection $current, ?string $since): void
    {
        $currentSince = $this->currentSince($subject, $current);
        if ($since === null || $since === $currentSince || $currentSince === TakingPeriod::FROM_START) {
            return;
        }

        if ($since === TakingPeriod::FROM_START) {
            $subject->pastSchedules()->delete();
        } else {
            // 前の時間割を、新しい境目の前の日までにする（境目を後ろへ動かしたら、すぐ前の時間割をそこまで延ばす）
            $previousEnd = self::shift($currentSince, -1);
            self::rows($subject)->where('ends_on', '<', TakingPeriod::NO_END)->where('starts_on', '>=', $since)->delete();
            self::rows($subject)->where('ends_on', '<', TakingPeriod::NO_END)
                ->where(static fn ($rows) => $rows->where('ends_on', '>=', $since)->orWhere('ends_on', $previousEnd))
                ->update(['ends_on' => self::shift($since, -1)]);
        }
        $current->each(static fn (SubjectSchedule $row): bool => $row->update(['starts_on' => $since]));
    }

    // その日より前に始まった時間割を、前の日までにする（その日から後に始まった時間割は、使わないことになるので消す）
    private function endBefore(Subject $subject, string $since): void
    {
        self::rows($subject)->where('starts_on', '>=', $since)->delete();
        self::rows($subject)->where('ends_on', '>=', $since)->update(['ends_on' => self::shift($since, -1)]);
    }

    /**
     * 「教室と担当教師」の行を入れ替える（曜日・時限は同じ）
     *
     * @param  Collection<int, SubjectSchedule>  $rows
     * @param  list<DayRow>  $days
     */
    private function replaceRooms(Collection $rows, array $days): void
    {
        $byDay = $rows->keyBy('day_of_week');
        foreach ($days as $day) {
            $row = $byDay->get($day['day_of_week']);
            $row?->rooms()->delete();
            $row?->rooms()->createMany($day['rooms']);
        }
    }

    /** @return Builder<SubjectSchedule> この授業の時間割（前の時間割も） */
    private static function rows(Subject $subject): Builder
    {
        return SubjectSchedule::query()->where('subject_id', $subject->id);
    }

    /**
     * 曜日・時限を比べられる形にする（曜日の順）
     *
     * @param  Collection<int, SubjectSchedule>  $rows
     * @return array<int, array{0: int, 1: int}> 曜日 => [開始の時限, 終了の時限]
     */
    private static function slotsOf(Collection $rows): array
    {
        $slots = [];
        foreach ($rows as $row) {
            $slots[$row->day_of_week] = [$row->period_start, $row->period_end];
        }
        ksort($slots);

        return $slots;
    }

    /**
     * @param  list<DayRow>  $days
     * @return array<int, array{0: int, 1: int}> slotsOf() と同じ形
     */
    private static function slotsIn(array $days): array
    {
        $slots = [];
        foreach ($days as $day) {
            $slots[$day['day_of_week']] = [$day['period_start'], $day['period_end']];
        }
        ksort($slots);

        return $slots;
    }

    private static function shift(string $day, int $days): string
    {
        return CarbonImmutable::parse($day)->addDays($days)->toDateString();
    }
}
