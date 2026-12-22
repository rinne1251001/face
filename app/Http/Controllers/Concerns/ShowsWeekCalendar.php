<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Http\Requests\DateQueryRequest;
use App\Models\AcademicYear;
use Illuminate\Support\Carbon;

// 1週間のカレンダー（partials.week-calendar）を出す画面で使う：表示する週と、◀・▶・カレンダーで選べる範囲
//   ?date=2026-11-24 … その日を含む週（省略すると今週。年度を渡した画面で、今日が年度の外なら年度の最初の週）
//   年度を渡した画面（クラス・生徒の分析）は、その年度のあいだだけ動ける。渡さない画面（教室・カメラ・教師）は制限しない
//   ?date= の形は、画面のメソッドの引数の DateQueryRequest で確かめてある（ここでは確かめない）
//   使うクラスは、コンストラクタで protected readonly ClockInterface $clock を受け取る（「今日」を時計から取る。UsesClock）
trait ShowsWeekCalendar
{
    use UsesClock; // calendarToday()

    /**
     * 表示する週の月曜日と、カレンダーの部品に渡す値（monday … WeekTimetable の build に渡す）
     *
     * @return array{monday: Carbon, isThisWeek: bool, hasPrevWeek: bool, hasNextWeek: bool, minDate: string|null, maxDate: string|null}
     */
    protected function calendarWeek(DateQueryRequest $request, ?AcademicYear $year = null): array
    {
        $today = $this->calendarToday();
        if ($request->filled('date')) {
            $date = Carbon::parse($request->string('date')->toString());
        } elseif ($year !== null && ! $today->between($year->start_date, $year->end_date)) {
            $date = Carbon::instance($year->start_date); // 今日が年度の外なら、年度の最初の週
        } else {
            $date = $today;
        }
        $monday = $date->copy()->startOfWeek(Carbon::MONDAY);

        return [
            'monday' => $monday,
            'isThisWeek' => $monday->isSameDay($today->copy()->startOfWeek(Carbon::MONDAY)),
            // 前の週・次の週が年度にかかっているか（かかっていなければ ◀・▶ を出さない。年度がなければいつも出す）
            'hasPrevWeek' => $year === null || $monday->copy()->subDay()->gte($year->start_date),
            'hasNextWeek' => $year === null || $monday->copy()->addWeek()->lte($year->end_date),
            // カレンダーで選べる日（年度がなければ制限しない。null なら部品は min・max を付けない）
            'minDate' => $year?->start_date->toDateString(),
            'maxDate' => $year?->end_date->toDateString(),
        ];
    }
}
