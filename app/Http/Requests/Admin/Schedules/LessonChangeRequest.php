<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Schedules;

use App\Models\ClassLessonChange;
use App\Models\Subject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// クラスの授業変更の登録（Admin\ScheduleController::storeLessonChange）
//   変更の種類（type）によって、送られてくる項目が違う（使わない項目は exclude_if・exclude_unless で外す）
//   読み取り専用の年度の日付か・その日の年度のクラス・授業か・そのクラスがその時限にその授業を受けるかなど、
//   データベースを見て確かめることは、コントローラーで続けて確かめる
class LessonChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $max = Subject::maxPeriod();
        $lessonFormat = 'regex:/^\d+:\d+:\d+$/'; // 「授業ID:開始時限:終了時限」

        return [
            'school_class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'type' => ['required', Rule::in(array_keys(ClassLessonChange::TYPES))],
            'date' => ['required', 'date_format:Y-m-d'],
            'lesson' => ['exclude_if:type,add', 'required', $lessonFormat],
            // 元の授業のうち、変更する時限（2時限以上続く授業で一部だけ変えるとき。省略すると全部）
            'lesson_period_start' => ['exclude_if:type,add', 'nullable', 'integer', "between:1,$max"],
            'lesson_period_end' => ['exclude_if:type,add', 'nullable', 'integer', "between:1,$max", 'gte:lesson_period_start'],
            'to_subject_id' => ['exclude_unless:type,change,add', 'required', 'integer', 'exists:subjects,id'],
            'to_date' => ['exclude_unless:type,move,swap', 'required', 'date_format:Y-m-d'],
            'to_period_start' => ['exclude_unless:type,move,add', 'required', 'integer', "between:1,$max"],
            'to_period_end' => ['exclude_unless:type,move,add', 'required', 'integer', "between:1,$max", 'gte:to_period_start'],
            'to_lesson' => ['exclude_unless:type,swap', 'required', $lessonFormat],
            // 相手の授業のうち、入れ替える時限（2時限以上続く授業で一部だけ入れ替えるとき。省略すると全部）
            'to_lesson_period_start' => ['exclude_unless:type,swap', 'nullable', 'integer', "between:1,$max"],
            'to_lesson_period_end' => ['exclude_unless:type,swap', 'nullable', 'integer', "between:1,$max", 'gte:to_lesson_period_start'],
            'note' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'school_class_id' => 'クラス',
            'type' => '変更の種類',
            'date' => '日付',
            'lesson' => '授業',
            'lesson_period_start' => '変更する時限（開始）',
            'lesson_period_end' => '変更する時限（終了）',
            'to_subject_id' => '代わりにする授業',
            'to_date' => '移動先・入れ替える相手の日付',
            'to_period_start' => '開始時限',
            'to_period_end' => '終了時限',
            'to_lesson' => '入れ替える相手の授業',
            'to_lesson_period_start' => '入れ替える時限（開始）',
            'to_lesson_period_end' => '入れ替える時限（終了）',
            'note' => 'メモ',
        ];
    }
}
