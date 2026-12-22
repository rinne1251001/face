<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// 日付で表示を切り替える画面（GET）の ?date=2026-11-24（省略すると今日・今週）
//   1週間のカレンダー（ShowsWeekCalendar）と、その日の出欠の表（教師の担当授業・担任のクラス）で使う
//   年・月・日の形かだけを確かめる。年度の範囲の外の日は、画面ごとに扱いを決める
//   見てよい画面かは、ルートの auth・->can(...) で、このチェックの前に確かめる
class DateQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 見てよいかは、ルートのミドルウェアで確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
