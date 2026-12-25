<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Checkin\RemoteTicket;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 出席URLの送信（学籍番号とキーワード・顔認証）は、整理券を持っているブラウザからだけ受け付ける（RemoteTicket）
 *   セッションを始めるより前に動かす（bootstrap/app.php の優先順）。整理券のない送信で、セッションのファイルを増やさないように
 *   ふだんは nginx が先に断っている（docs/operations.md）。nginx の設定がない環境でも、同じ動きになるように、ここでも確かめる
 *   返事の result が ticket なら、画面（remote-checkin.js）は整理券をもらい直して、送り直す
 *
 * CSRF：出席URLの送信は、セッションのトークンを使わない（画面を開くときにセッションを作らないため）
 *   整理券のクッキーは SameSite=Lax なので、ほかのサイトから送らせた POST には付かず、ここで断られる
 *   ブラウザが Sec-Fetch-Site を付けていれば、同じサイトの画面からの送信かも確かめる
 */
final readonly class RequireRemoteTicket
{
    public function __construct(private RemoteTicket $tickets) {}

    public function handle(Request $request, Closure $next): Response
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if ($this->tickets->read($request) === null || ($site !== null && $site !== 'same-origin')) {
            return response()->json([
                'result' => 'ticket',
                'message' => '画面を開いてから時間がたちました。ページを再読み込みしてください。',
            ], Response::HTTP_FORBIDDEN);
        }

        /** @var Response */
        return $next($request);
    }
}
