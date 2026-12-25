<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\OldInput;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * ほぼ同時に同じものが登録されて、一意制約に当たったエラーを、500 ではなく、入力を残したまま前の画面に戻す（bootstrap/app.php の withExceptions）
 *   入力のチェック（unique）を通ってから保存するまでの間に、ほかの画面から同じ学籍番号・ログインID などが登録されたとき。
 *   保存のボタンを続けて2回押したとき（通信が遅いときに起きやすい）も、ここに来る（1回目は登録できている）
 *   保存はトランザクションの中でしているので、途中まで登録されることはない。
 *   もう一度保存すると、入力のチェックが、どの項目が重なっているかを項目ごとに知らせる
 *
 * 変えるのは、管理者・教師の画面のフォームからの保存だけ
 *   JSON の返事（受付の端末・顔写真の登録など）は変えない。受付の端末は、返事の番号で「送り直す・あきらめる」を決めているため
 *   もとの例外は、ふだんどおりログに残る（ここで変えるのは返事だけ）
 */
final readonly class AlreadyRegistered
{
    public const MESSAGE = 'ほぼ同時に、同じ内容がすでに登録されていたため、保存しませんでした（保存のボタンを2回押したときは、1回目で登録できています）。'
        .'一覧で確かめてください。入力した内容は残してあります。';

    // 前の画面に戻す返事（変えないリクエストなら null。ふだんどおりの返事にする）
    public static function response(UniqueConstraintViolationException $e, Request $request): ?RedirectResponse
    {
        if ($request->isMethodSafe() || $request->expectsJson() || $request->ajax() || ! $request->routeIs('admin.*', 'teacher.*')) {
            return null;
        }

        return redirect(url()->previous())
            ->withInput($request->except(OldInput::DONT_FLASH)) // 入力のチェックは通っているので、文字の欄に配列が入っていることはない
            ->with('error', self::MESSAGE);
    }
}
