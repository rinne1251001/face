<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Schedules;

use App\Http\Requests\DateQueryRequest;

// 時間割の画面（Admin\ScheduleController::index）
//   ?date=2026-11-09 … その日を含む週（省略すると今週）
//   ?month=2026-12   … 月のカレンダー（省略すると ?date= の日付（なければ今日）の月）
class ScheduleIndexRequest extends DateQueryRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return parent::rules() + [
            'month' => ['nullable', 'date_format:Y-m'],
        ];
    }
}
