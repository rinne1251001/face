<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use App\Enums\AttendanceStatus;
use App\Http\Requests\Concerns\ReadsShownStatuses;
use Illuminate\Validation\Rule;

// 担当授業の表から、出欠をまとめて変更する（Teacher\AttendanceController::update。変更したセルだけが送られてくる）
//   statuses[生徒ID][時限] = present / absent / excused / late、または未記録（AttendanceStatus::UNRECORDED）
//   before … 画面に出ていた、変える前の出欠（JSON。キーは「生徒ID-時限」。ReadsShownStatuses）。いまの記録がこれと違うセルは反映しない
//   その日の表にある生徒・時限かは、コントローラーで LessonRoster を見て確かめる
class SubjectAttendanceRequest extends AttendanceDateRequest
{
    use ReadsShownStatuses; // shownStatus()（画面に出ていた、変える前の出欠）

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return parent::rules() + [
            'before' => ['nullable', 'string', 'json'],
            'statuses' => ['nullable', 'array'],
            'statuses.*' => ['array'],
            'statuses.*.*' => ['required', Rule::in(AttendanceStatus::formValues())],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'date.before_or_equal' => '未来の日付の出席は、まだ登録できません。',
            'statuses.*.*.in' => '出欠の選び方が正しくありません。',
        ];
    }

    /** @return array<array-key, array<array-key, string>> 生徒ID => 時限 => 出欠（送られてこなければ空） */
    public function statuses(): array
    {
        /** @var array<array-key, array<array-key, string>> */
        return (array) $this->safe()->input('statuses', []);
    }
}
