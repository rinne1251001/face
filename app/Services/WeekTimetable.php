<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Subject;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

// 1週間の時間割の表（管理者のスケジュール画面の表と、教師のホームの「担当授業」「担当クラス」のカレンダー、
// 管理者のクラス・生徒・教師・教室・カメラの詳細、教師の分析（クラス・生徒）のカレンダー）
//   祝日・休校・振替・変則授業・クラスの授業変更を反映する
//   build() … 渡した授業の時間割（クラスを渡すと、そのクラスが受ける時限だけ）
//   buildForClassroom() … ある教室で行う授業の時間割（教室のカメラが受け付ける授業と同じ。ClassroomLessons）
//   $detail … 授業名の下に出す一言を返す関数（授業・日付・時限を受け取る。教室名・先生の名前。LessonPlaces）
//              渡さなければ何も出さない（管理者のスケジュールの表）
class WeekTimetable
{
    public function __construct(private SchoolCalendar $calendar) {}

    /**
     * @param  Collection<int, Subject>  $subjects  表に出す授業（schedules と academicYear を読み込み、
     *                                              授業ごとのクラスは SubjectClassMap::apply() で入れておく。入れていなければ students.enrollments を読み込む）
     * @param  int|null  $classId  クラスの時間割にするときは、そのクラスのID（そのクラスが受ける時限だけを出す）
     * @param  (Closure(Subject, Carbon, int): ?string)|null  $detail  授業名の下に出す一言（LessonPlaces の forClass() など）
     * @return array{days: Collection<int, array{date: Carbon, label: string, note: string|null, off: bool}>, grid: array<int, array<string, array<int, array{id: int, name: string, special: bool, detail: string|null}>>>, lastPeriod: int}
     */
    public function build(Carbon $monday, Collection $subjects, ?int $classId = null, ?Closure $detail = null): array
    {
        $days = $this->days($monday);

        // $grid[時限]['2026-11-30'] = その枠の授業の一覧（id … 授業の ID、name … 授業名、special … 変則授業なら true）
        $grid = [];
        foreach ($days as $day) {
            foreach ($subjects as $subject) {
                // 授業変更を反映した時限（全てのクラスがやめた時限は、ここに出てこない）
                foreach ($subject->periodsOn($day['date']) as $period) {
                    // クラスの時間割：そのクラスが受ける時限だけ（授業変更でやめた時限は出さず、移ってきた授業は出す）
                    if ($classId !== null && ! in_array($classId, $subject->classIdsOn($day['date'], $period), true)) {
                        continue;
                    }
                    $grid[$period][$day['date']->toDateString()][] = $this->item($subject, $day['date'], $period, $detail);
                }
            }
        }

        return $this->finish($days, $grid);
    }

    /**
     * ある教室で行う授業の時間割（教室の詳細・カメラの詳細のカレンダー）
     *   どの教室で行うかは、教室のカメラの受付と同じ決め方（ClassroomLessons::in()。時間割の「教室と担当教師」の行・ホームルームの教室）
     *   日ごとに、その日を含む年度の授業から探す（年度の変わり目の週でも、それぞれの年度の授業が出る）
     *
     * @param  (Closure(Subject, Carbon, int): ?string)|null  $detail  授業名の下に出す一言（LessonPlaces の teachersIn() など）
     * @return array{days: Collection<int, array{date: Carbon, label: string, note: string|null, off: bool}>, grid: array<int, array<string, array<int, array{id: int, name: string, special: bool, detail: string|null}>>>, lastPeriod: int}
     */
    public function buildForClassroom(Carbon $monday, int $classroomId, ClassroomLessons $lessons, ?Closure $detail = null): array
    {
        $days = $this->days($monday);

        $grid = [];
        foreach ($days as $day) {
            foreach ($lessons->in($classroomId, $day['date']) as $slot) {
                $grid[$slot->period][$day['date']->toDateString()][] = $this->item($slot->subject, $day['date'], $slot->period, $detail);
            }
        }

        return $this->finish($days, $grid);
    }

    /**
     * 月〜日の7日分：日付・曜日・その日の説明（祝日・休校・振替）
     * （土日は、授業の表を作ったあとで「授業がある日」だけに絞り込む。finish()）
     *
     * @return Collection<int, array{date: Carbon, label: string, note: string|null, off: bool}>
     */
    private function days(Carbon $monday): Collection
    {
        // 日付ごとに SQL を出さないように、その週の休校・振替・変則授業・授業変更をまとめて読み込んでおく
        $this->calendar->preload($monday, $monday->copy()->addDays(6));

        return collect(range(0, 6))->map(function (int $i) use ($monday) {
            $date = $monday->copy()->addDays($i);

            return [
                'date' => $date,
                'label' => Subject::DAYS[$date->dayOfWeekIso],
                'note' => $this->calendar->dayNote($date),            // 例：祝日（文化の日）、水曜の時間割（振替）
                'off' => $this->calendar->timetableDay($date) === null, // 毎週の授業がない日
            ];
        });
    }

    /**
     * 表の1枠に出す授業（special … 毎週の時間割にはなく、その日だけの変則授業の時限なら true、detail … 授業名の下に出す一言）
     *
     * @param  (Closure(Subject, Carbon, int): ?string)|null  $detail
     * @return array{id: int, name: string, special: bool, detail: string|null}
     */
    private function item(Subject $subject, Carbon $date, int $period, ?Closure $detail): array
    {
        $weekly = $subject->scheduleOn($date)?->periods() ?? [];       // 毎週の時間割
        $special = $subject->specialClassOn($date)?->periods() ?? []; // その日だけの変則授業

        return [
            'id' => $subject->id,
            'name' => $subject->name,
            'special' => ! in_array($period, $weekly, true) && in_array($period, $special, true),
            'detail' => $detail !== null ? $detail($subject, $date, $period) : null,
        ];
    }

    /**
     * 土日をしぼり込み、表示する最後の時限を決める
     *
     * @param  Collection<int, array{date: Carbon, label: string, note: string|null, off: bool}>  $days
     * @param  array<int, array<string, array<int, array{id: int, name: string, special: bool, detail: string|null}>>>  $grid
     * @return array{days: Collection<int, array{date: Carbon, label: string, note: string|null, off: bool}>, grid: array<int, array<string, array<int, array{id: int, name: string, special: bool, detail: string|null}>>>, lastPeriod: int}
     */
    private function finish(Collection $days, array $grid): array
    {
        // 土日は、その日に授業が1つでもあるときだけ表示する（月〜金はいつも表示）
        $hasLessons = fn (Carbon $date) => collect($grid)->contains(fn ($byDate) => isset($byDate[$date->toDateString()]));
        $days = $days->filter(fn ($day) => $day['date']->isWeekday() || $hasLessons($day['date']))->values();

        // 表示する最後の時限：6限（config の always_shown_periods）まではいつも表示し、
        // それより後ろの時限（7限）は、その週に授業があるときだけ表示する
        $lastPeriod = max([config()->integer('school.always_shown_periods'), ...array_keys($grid)]);

        return ['days' => $days, 'grid' => $grid, 'lastPeriod' => $lastPeriod];
    }
}
