<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理者の画面（ログイン画面を含む）を開ける接続元を絞る（config/school.php の admin_allowed_ips。.env の ADMIN_ALLOWED_IPS）
 *   管理者はすべての顔写真と生徒の情報を見られるので、学内の接続元だけにできるようにする
 *   ・IP アドレスは 1つずつ（192.168.1.10）でも、範囲（10.0.0.0/8）でも書ける
 *   ・* … どこからでも開ける（絞らないことを、わざと書いて選ぶ）
 *   ・空 … 本番（APP_ENV=production）では、だれも開けない（書き忘れたまま、インターネットから開ける状態にしないように）
 *          開発・テストの環境では、これまでどおり絞らない
 *   リバースプロキシの後ろでは、.env の TRUSTED_PROXIES にプロキシの IP を書かないと（config/trustedproxy.php）、プロキシの IP で判定される
 */
final class RestrictAdminIps
{
    // どこからでも開ける
    public const ANY = '*';

    public function __construct(
        private readonly Application $app,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $allowed */
        $allowed = array_values(array_filter((array) config('school.admin_allowed_ips', []), 'is_string'));

        if (in_array(self::ANY, $allowed, true)) {
            return $next($request);
        }

        if ($allowed === []) {
            if ($this->app->isProduction()) {
                // 画面には設定の名前を出さない（だれでも見られるため）。管理する人はログで原因が分かる
                Log::warning('ADMIN_ALLOWED_IPS が空のため、管理者の画面を断りました。学内の接続元を書くか、どこからでも開けるなら * を書いてください。', [
                    'ip' => $request->ip(),
                    'path' => $request->path(),
                ]);
                abort(403, '管理者の画面を開ける接続元が、まだ設定されていません。');
            }

            return $next($request);
        }

        if (! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            abort(403, 'この接続元からは、管理者の画面を開けません。');
        }

        return $next($request);
    }
}
