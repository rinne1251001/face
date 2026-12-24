<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 生徒の、毎日の登校時間（生徒の分析の「登校時間」）
 *
 * 登校時間 … その日の出席・遅刻の記録のうち、いちばん早い打刻の時刻（attendances.checked_at。どの授業・どの時限の受付でもよい）
 *   ・先生が手動で付けた記録には、打刻の時刻がない（checked_at が null）ので使わない。付けた時刻（created_at）は、登校した時刻ではないため
 *     顔認証などの記録を、先生があとから出席・遅刻に変えたものは、もとの打刻の時刻が残っているので使う
 *   ・先生が欠席・公欠に変えた記録の打刻は使わない（本人ではなかった、などと先生が確かめたもの）
 *   ・出席URL（在宅でも使える）の打刻も使い、画面で見分けられるようにする（url が true）
 *
 * 開始時限 … その日に、この生徒が受けるはずのいちばん早い時限（休んでいても、授業が始まる時限）
 *   時間割に、祝日・休校・振替・変則授業・クラスの授業変更を反映する。その日のクラス（PastClass）・受講の期間（TakingPeriod）・休学と退学（StudentLeave）も見る
 *   時間割にない時限でも、この生徒に出欠の記録があれば数える（手動で記録しただけの日など）
 *
 * 出す日 … 年度の初めから今日までの、上の時限がある日（登校していない日も出す。time が null）
 */
final readonly class ArrivalTimes
{
    public function __construct(private SchoolCalendar $calendar) {}

    /**
     * @param  Collection<int, Subject>  $subjects  この生徒が、この年度に受けている・受けていた授業（schedules・academicYear を読み込んでおく）
     * @param  int|null  $classId  いまのクラス（未定なら null）
     * @param  CarbonImmutable  $today  集計と同じ「今日」（AttendanceStats::now()）
     * @return array<string, list<array{date: CarbonImmutable, period: int, time: string|null, url: bool, manual: bool}>>
     *                                                                                                                    月（'2026-12'）=> 新しい日から順。manual … 出席・遅刻だが、手動の記録しかなくて時刻がわからない日
     */
    public function forStudent(Student $student, Collection $subjects, AcademicYear $year, ?int $classId, CarbonImmutable $today): array
    {
        $from = CarbonImmutable::instance($year->start_date)->startOfDay();
        $to = $today->startOfDay()->min($year->end_date)->startOfDay();
        if ($to->lt($from) || $subjects->isEmpty()) {
            return [];
        }

        $first = $this->firstPeriods($student, $subjects, $year, $classId, $from, $to);
        $punches = [];
        foreach (Attendance::query()
            ->where('student_id', $student->id)
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['date', 'period', 'status', 'method', 'checked_at']) as $record) {
            $day = substr($record->date, 0, 10);
            $first[$day] = min($first[$day] ?? $record->period, $record->period);
            if ($record->status === AttendanceStatus::Present || $record->status === AttendanceStatus::Late) {
                $punches[$day][] = $record;
            }
        }
        krsort($first);

        $months = [];
        foreach ($first as $day => $period) {
            $earliest = collect($punches[$day] ?? [])->whereNotNull('checked_at')->sortBy('checked_at')->first();
            $months[substr($day, 0, 7)][] = [
                'date' => CarbonImmutable::parse($day),
                'period' => $period,
                'time' => $earliest?->checked_at?->format('H:i'),
                'url' => $earliest?->method === AttendanceMethod::Url,
                'manual' => $earliest === null && isset($punches[$day]),
            ];
        }

        return $months;
    }

    /**
     * 時間割の上での、日ごとの開始時限（授業がない日は入れない）
     *
     * @param  Collection<int, Subject>  $subjects
     * @return array<string, int> 'Y-m-d' => 時限
     */
    private function firstPeriods(Student $student, Collection $subjects, AcademicYear $year, ?int $classId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $this->calendar->preload($from, $to); // 1年分の休校・振替・授業変更をまとめて読む（日ごとに SQL を出さないため）
        $past = PastClass::ofStudents([$student->id], $year->id);
        $away = StudentLeave::periodsFor([$student->id], $from, $to)[$student->id] ?? [];
        $taking = [];
        foreach (DB::table(TakingPeriod::TABLE)->where('student_id', $student->id)->whereIn('subject_id', $subjects->pluck('id'))->get(['subject_id', 'starts_on', 'ends_on']) as $row) {
            $taking[is_numeric($row->subject_id) ? (int) $row->subject_id : 0][] = TakingPeriod::of($row);
        }

        // この生徒のクラスだけが受けている授業として、時限を求める（Subject::periodsOn()・classIdsOn()）。画面のほかの集計に影響しないように、複製を使う
        $own = $subjects->map(static fn (Subject $subject): Subject => clone $subject);

        $first = [];
        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $day = $date->toDateString();
            if (StudentLeave::covers($away, $day)) {
                continue;
            }
            $classOn = PastClass::classesOn([$student->id => $classId], $past, $day)[$student->id];
            foreach ($own as $subject) {
                if (! TakingPeriod::covers($taking[$subject->id] ?? [], $day)) {
                    continue;
                }
                $subject->useClassIds($classOn === null ? [] : [$classOn]);
                foreach ($subject->periodsOn($date) as $period) {
                    if (LessonRoster::classTakes($classOn, $subject->classIdsOn($date, $period))) {
                        $first[$day] = min($first[$day] ?? $period, $period);
                    }
                }
            }
        }

        return $first;
    }
}
