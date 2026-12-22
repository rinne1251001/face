<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 受付の POST（使い捨ての値・入校証のタッチ・顔認証）で、PHP が計算してよい秒数を短くする
 *   （config/school.php の checkin.time_limit_seconds。ふつう 10 秒）
 *   端末は 8 秒で待つのをやめて送り直すので、それより長く計算し続けても、返事は使われない。
 *   超えたら Laravel が止まった処理をエラーにし、App\Exceptions\ServerBusy が 503 + Retry-After にする
 *   （受付の書き込みは request_id で冪等なので、送り直せば正しく記録される）
 *
 * PHP の set_time_limit() が数えるのは、PHP 自身の計算の時間だけ（データベースの待ちは数えない）
 *   データベースのロック待ちは config/database.php の DB_LOCK_WAIT_TIMEOUT で切る
 *   待ち時間も含めた全体の上限は、PHP-FPM の request_terminate_timeout（必ず設定する。docs/operations.md）で決める
 *
 * 返事を作ったら、もとの上限に戻す（返事のあとの処理 defer() や、同じプロセスで続くテストを、この上限で止めないように）
 */
final class LimitCheckinTime
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $seconds = config()->integer('school.checkin.time_limit_seconds', 10);
        if ($seconds < 1 || ! function_exists('set_time_limit')) {
            return $next($request);
        }

        $previous = (int) ini_get('max_execution_time');
        set_time_limit($seconds);
        try {
            return $next($request);
        } finally {
            set_time_limit($previous);
        }
    }
}
