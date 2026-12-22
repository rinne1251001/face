<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Schedules;

use App\Models\Subject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 休校・振替の登録（Admin\ScheduleController::storeDay）
//   日付は「個別に選ぶ」（date_mode=dates：dates[] に飛び飛びの日付を何日でも）か
//   「期間で選ぶ」（date_mode=range：start_date〜end_date の毎日）
//   読み取り専用の年度の日付か・振替の週が年度の中かなど、データベースを見て確かめることは、コントローラーで続けて確かめる
class CalendarDayRequest extends FormRequest
{
    // 休校・振替を、一度に登録できる日数（期間なら1年分まで）
    public const MAX_DAYS = 366;

    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    // 個別の日付の、空の欄は無視する（「＋ 日付を追加」で増やして、何も入れなかった欄）
    protected function prepareForValidation(): void
    {
        if ($this->has('dates')) {
            $this->merge(['dates' => $this->collect('dates')->filter(fn ($value) => filled($value))->values()->all()]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'date_mode' => ['required', Rule::in(['dates', 'range'])],
            // 個別に選ぶ：日付を1つ以上（同じ日付を2回は入れない）
            'dates' => ['exclude_unless:date_mode,dates', 'required', 'array', 'max:'.self::MAX_DAYS],
            'dates.*' => ['exclude_unless:date_mode,dates', 'date_format:Y-m-d', 'distinct'],
            // 期間で選ぶ：開始日〜終了日の毎日（1日だけなら、開始日と終了日を同じ日に）
            'start_date' => ['exclude_unless:date_mode,range', 'required', 'date_format:Y-m-d'],
            'end_date' => ['exclude_unless:date_mode,range', 'required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'day_of_week' => ['nullable', 'integer', Rule::in(array_keys(Subject::DAYS))], // 空なら休校
            'week' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'dates.required' => '日付を1つ以上選んでください。',
            'dates.max' => '日付は、一度に'.self::MAX_DAYS.'日までにしてください。',
            'dates.*.distinct' => ':attributeが、ほかの欄と同じ日付です。',
            'end_date.after_or_equal' => '終了日は、開始日と同じ日か、それより後にしてください。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'date_mode' => '日付の選び方',
            'dates' => '日付',
            'dates.*' => ':position番目の日付',
            'start_date' => '開始日',
            'end_date' => '終了日',
            'day_of_week' => '時間割',
            'week' => '週',
            'note' => 'メモ',
        ];
    }
}
