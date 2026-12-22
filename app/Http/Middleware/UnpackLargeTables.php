<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 項目の多いフォームが、1つの JSON にまとめて送ってきた表を、ふつうに送られた項目と同じ形に戻す
 *   PHP は、1回の送信で max_input_vars 個（既定 1000）までしか項目を受け取らず、うしろの項目を黙って捨てる。
 *   1人（1行）につき何項目もある表をそのまま送ると、人数の多い授業や年度更新で、うしろの行がなくなったまま保存されてしまうので、
 *   画面（resources/views/admin/partials/form-end.blade.php）が、大きな表を FIELD という1項目の JSON にまとめる
 *     {"student_ids": {"0": "12", "1": "15"}, "student_rooms": {"12": {"1": "3"}}} … 項目の名前の [ ] の中が、そのままキーになる
 *   戻したあとは、FormRequest も「前回の入力」（old()）も、表をそのまま送ったときと同じように読める
 *   ・空白を除く（TrimStrings）・空の文字を null にする（ConvertEmptyStringsToNull）より前に動かす（bootstrap/app.php）
 *   ・表（配列）だけを受け取る。_token・_method などの1つの値は、この JSON では変えられない
 *   ・JSON を読めないときは、フォームの最後の印（END）を外す。途中で切れたのと同じ扱いになり、保存しない（RequiresFormEnd）
 */
final readonly class UnpackLargeTables
{
    public const FIELD = 'large_tables';

    public const END = 'form_end'; // フォームのいちばん最後の項目（最後まで届いた印）

    private const DEPTH = 10; // JSON の入れ子の深さの上限（いまの表は、深くても5段）

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $input = $request->request->all();
        if (! array_key_exists(self::FIELD, $input)) {
            return $next($request);
        }

        $request->request->remove(self::FIELD);
        $tables = is_string($input[self::FIELD]) ? json_decode($input[self::FIELD], true, self::DEPTH) : null;
        if (is_array($tables)) {
            $request->request->add(array_filter(
                $tables,
                static fn (mixed $table, int|string $name): bool => is_string($name) && is_array($table),
                ARRAY_FILTER_USE_BOTH,
            ));
        } else {
            $request->request->remove(self::END);
        }

        return $next($request);
    }
}
