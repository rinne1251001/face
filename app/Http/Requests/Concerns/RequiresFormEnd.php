<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Http\Middleware\UnpackLargeTables;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 項目の多いフォームが、最後まで届いたかを確かめる（授業の登録・編集、生徒の一斉追加、年度更新）
 *   フォームのいちばん最後に form_end=1 を置いてある（resources/views/admin/partials/form-end.blade.php）。
 *   これがなければ、PHP の max_input_vars を超えて、うしろの項目が捨てられている（または、更新する前に開いた古い画面）ので、何も保存しない
 *   ・ログイン・読み取り専用の年度などの確認（authorize()）のあと、入力のチェックより前に断る
 *     （途中で切れた値のエラーを並べても、直しようがないため）
 *   ・「前回の入力」は戻さない。切れたあとの表を画面に出すと、そのまま保存し直されて、うしろの行がなくなってしまうため
 */
trait RequiresFormEnd
{
    protected function getValidatorInstance(): Validator
    {
        if ($this->input(UnpackLargeTables::END) !== '1') {
            $message = '送信した内容が途中で切れていたため、保存していません。この画面を読み込み直してから、もう一度入力してください。'
                .'くり返すときは、サーバーの PHP の設定（max_input_vars）を大きくしてください。';

            throw new HttpResponseException($this->expectsJson()
                ? response()->json(['message' => $message], 422)
                : redirect()->to(url()->previous())->with('error', $message));
        }

        return parent::getValidatorInstance();
    }
}
