<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理者の画面（ログイン画面を含む）を開ける接続元を絞る（config/school.php の admin_allowed_ips。.env の ADMIN_ALLOWED_IPS）
 *   管理者はすべての顔写真と生徒の情報を見られるので、学内の接続元だけにできるようにする
 *   一覧が空なら絞らない（開発環境・はじめて設定するとき）
 *   IP アドレスは 1つずつ（192.168.1.10）でも、範囲（10.0.0.0/8）でも書ける
 *   リバースプロキシの後ろでは、bootstrap/app.php の trustProxies を設定しないと、プロキシの IP で判定される
 */
final class RestrictAdminIps
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $allowed */
        $allowed = array_values(array_filter((array) config('school.admin_allowed_ips', []), 'is_string'));

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            abort(403, 'この接続元からは、管理者の画面を開けません。');
        }

        return $next($request);
    }
}