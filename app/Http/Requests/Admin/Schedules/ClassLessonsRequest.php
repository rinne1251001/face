<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Schedules;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

// あるクラスの、ある日の授業の一覧（Admin\ScheduleController::lessons。授業変更の画面の JavaScript から呼ぶ）
class ClassLessonsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'school_class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function classId(): int
    {
        return $this->integer('school_class_id');
    }

    // 送られてきた日（0 時）
    public function lessonDate(): Carbon
    {
        return Carbon::parse($this->string('date')->toString());
    }
}
