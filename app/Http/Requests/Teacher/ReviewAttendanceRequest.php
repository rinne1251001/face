<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

/**
 * 「要確認」の打刻（needs_review）を、まとめて確認済みにする（Teacher\AttendanceController::review・Teacher\ClassController::review）
 *   送られてくるのは、表の日付と、画面に「要確認」と出ていた記録の ID（ids[]）
 *   画面を開いたあとで届いた打刻は、先生がまだ見ていないので、確認済みにしない（ID が入っていない）
 *   ほかの授業・ほかの日の記録の ID が入っていても、コントローラーで絞り込むので、変わらない
 */
class ReviewAttendanceRequest extends AttendanceDateRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return parent::rules() + [
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['ids.required' => '画面が古いため、確認済みにできませんでした。ページを再読み込みして、「要確認」の打刻を確かめてから、もう一度押してください。'];
    }

    /** @return list<int> 画面に「要確認」と出ていた記録の ID */
    public function attendanceIds(): array
    {
        return array_values(array_unique(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, (array) $this->validated('ids'))));
    }
}
