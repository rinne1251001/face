<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\Student;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 休学・退学の欄（生徒の編集画面の下）へ戻す
 *   Admin\StudentLeaveController と、その入力のチェック（Requests\Admin\StudentLeaveRequest・StudentLeaveEndDateRequest）で使う
 *   入力エラーは、エラーの袋 leave に入れて、生徒の編集画面に戻す（入力した値は leave_input に入れる）
 *     ふつうの入力エラー（withInput）にすると、編集画面の授業・照合の対象のチェックが「さっきの入力」として空になってしまうため
 */
trait RedirectsToLeaveForm
{
    // 「登録」の欄に戻す値
    private const LEAVE_FIELDS = ['type', 'start_date', 'end_date', 'note'];

    // 戻る先：さっき開いていた生徒の編集画面（フォームの year。なければ年度を付けずに開く）
    protected function leaveEditUrl(Request $request, Student $student): string
    {
        $year = $request->integer('year');

        return route('admin.students.edit', $year > 0 ? [$student, 'year' => $year] : [$student]);
    }

    /**
     * 入力エラーで、生徒の編集画面に戻す（エラーの袋 leave と、入力した値 leave_input）
     * 最終日の変更（update）のときは、入力した値を「登録」の欄に戻さない（keepInput: false）
     *
     * @param  array<string, string|array<string>>  $errors  項目 => メッセージ（Validator の errors()->toArray() もそのまま渡せる）
     */
    protected function backToLeaveForm(Request $request, Student $student, array $errors, bool $keepInput = true): RedirectResponse
    {
        $redirect = redirect()
            ->to($this->leaveEditUrl($request, $student).'#leaves')
            ->withErrors($errors, 'leave');

        return $keepInput ? $redirect->with('leave_input', $request->only(self::LEAVE_FIELDS)) : $redirect;
    }
}
