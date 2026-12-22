<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Actions\Attendance\ManualChangeResult;
use App\Enums\AttendanceStatus;
use App\Models\Student;
use Illuminate\Http\RedirectResponse;

/**
 * 表から変えた出欠の結果を、先生に知らせる（担当授業の表・担任のクラスの表で共通）
 *   画面を開いたあとで変わっていて反映しなかったセルは、生徒・時限・いまの記録を出す（数が多いときは、はじめの数件と残りの件数）
 */
trait ReportsManualChanges
{
    private const CONFLICTS_SHOWN = 5;

    private function withChangeResult(RedirectResponse $response, ManualChangeResult $result): RedirectResponse
    {
        if ($result->conflicts === []) {
            return $response->with('status', $result->applied > 0 ? "出欠を{$result->applied}件変更しました。" : '変更はありませんでした。');
        }

        $shown = array_slice($result->conflicts, 0, self::CONFLICTS_SHOWN);
        $names = Student::query()
            ->whereKey(array_map(static fn (array $conflict): int => $conflict['change']->studentId, $shown))
            ->pluck('name', 'id');
        $cells = array_map(static function (array $conflict) use ($names): string {
            $name = $names->get($conflict['change']->studentId);
            $name = is_string($name) ? $name : '';
            $current = $conflict['current'] instanceof AttendanceStatus ? $conflict['current']->label() : '未記録';

            return "{$name} {$conflict['change']->period}限（いまは{$current}）";
        }, $shown);
        $count = count($result->conflicts);
        $rest = $count - count($shown);
        $list = implode('、', $cells).($rest > 0 ? " ほか{$rest}件" : '');

        if ($result->applied > 0) {
            $response->with('status', "出欠を{$result->applied}件変更しました。");
        }

        return $response->with('error', "画面を開いたあとで、受付やほかの先生の変更が入っていたため、次の{$count}件は反映しませんでした。"
            ."表のいまの記録を確かめてから、もう一度変更してください：{$list}");
    }
}
