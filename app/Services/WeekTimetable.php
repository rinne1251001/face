<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Subject;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

// 1週間の時間割の表（管理者のスケジュール画面の表と、教師のホームの「担当授業」「担当クラス」のカレンダー）
//   祝日・休校・振替・変則授業・クラスの授業変更を反映する
class WeekTimetable
{
    public function __construct(private SchoolCalendar $calendar) {}

    /**
     * @param  Collection<int, Subject>  $subjects  表に出す授業（schedules と academicYear を読み込み、
     *                                            授業ごとのクラスは SubjectClassMap::apply() で入れておく。入れていなければ students.enrollments を読み込む）
     * @param  int|null  $classId  クラスの時間割にするときは、そのクラスのID（そのクラスが受ける時限だけを出す）
     * @return array{days: Collection<int, array{date: Carbon, label: string, note: string|null, off: bool}>, grid: array<int, array<string, array<int, array{id: int, name: string, special: bool}>>>, lastPeriod: int}
     */
    public function build(Carbon $monday, Collection $subjects, ?int $classId = null): array
    {
        // 日付ごとに SQL を出さないように、その週の休校・振替・変則授業・授業変更をまとめて読み込んでおく
        $this->calendar->preload($monday, $monday->copy()->addDays(6));

        // 月〜日の7日分：日付・曜日・その日の説明（祝日・休校・振替）
        // （土日は、授業の表を作ったあとで「授業がある日」だけに絞り込む）
        $days = collect(range(0, 6))->map(function (int $i) use ($monday) {
            $date = $monday->copy()->addDays($i);

            return [
                'date' => $date,
                'label' => Subject::DAYS[$date->dayOfWeekIso],
                'note' => $this->calendar->dayNote($date),            // 例：祝日（文化の日）、水曜の時間割（振替）
                'off' => $this->calendar->timetableDay($date) === null, // 毎週の授業がない日
            ];
        });

        // $grid[時限]['2026-11-30'] = その枠の授業の一覧（id … 授業の ID、name … 授業名、special … 変則授業なら true）
        $grid = [];
        foreach ($days as $day) {
            $key = $day['date']->toDateString();
            foreach ($subjects as $subject) {
                $weekly = $subject->scheduleOn($day['date'])?->periods() ?? [];       // 毎週の時間割
                $special = $subject->specialClassOn($day['date'])?->periods() ?? []; // その日だけの変則授業

                // 授業変更を反映した時限（全てのクラスがやめた時限は、ここに出てこない）
                foreach ($subject->periodsOn($day['date']) as $period) {
                    // クラスの時間割：そのクラスが受ける時限だけ（授業変更でやめた時限は出さず、移ってきた授業は出す）
                    if ($classId !== null && ! in_array($classId, $subject->classIdsOn($day['date'], $period), true)) {
                        continue;
                    }
                    $grid[$period][$key][] = [
                        'id' => $subject->id,
                        'name' => $subject->name,
                        'special' => ! in_array($period, $weekly, true) && in_array($period, $special, true),
                    ];
                }
            }
        }

        // 土日は、その日に授業が1つでもあるときだけ表示する（月〜金はいつも表示）
        $hasLessons = fn (Carbon $date) => collect($grid)->contains(fn ($byDate) => isset($byDate[$date->toDateString()]));
        $days = $days->filter(fn ($day) => $day['date']->isWeekday() || $hasLessons($day['date']))->values();

        // 表示する最後の時限：6限（config の always_shown_periods）まではいつも表示し、
        // それより後ろの時限（7限）は、その週に授業があるときだけ表示する
        $lastPeriod = max([config()->integer('school.always_shown_periods'), ...array_keys($grid)]);

        return ['days' => $days, 'grid' => $grid, 'lastPeriod' => $lastPeriod];
    }
}