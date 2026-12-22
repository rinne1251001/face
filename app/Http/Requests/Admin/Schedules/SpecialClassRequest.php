<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Schedules;

use App\Models\Subject;
use Illuminate\Foundation\Http\FormRequest;

// 変則授業の登録（Admin\ScheduleController::storeSpecialClass）
//   読み取り専用の年度の日付か・授業の年度の中の日付かは、コントローラーで続けて確かめる
class SpecialClassRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $max = Subject::maxPeriod();

        return [
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'period_start' => ['required', 'integer', "between:1,$max"],
            // 終了時限は開始時限以上（1限だけなら開始と同じ）
            'period_end' => ['required', 'integer', "between:1,$max", 'gte:period_start'],
            'note' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'subject_id' => '授業',
            'date' => '日付',
            'period_start' => '開始時限',
            'period_end' => '終了時限',
            'note' => 'メモ',
        ];
    }
}
