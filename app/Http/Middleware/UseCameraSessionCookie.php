<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 教室のカメラの画面（/camera/...）だけ、別のセッションのクッキーを使う（config/session.php の camera_cookie・camera_domain）
 *   同じブラウザで先生・管理者がログイン・ログアウトしても、カメラのログインと受付の状態（一時停止・受付の方法）は消えない
 *   セッションを始める（StartSession）より前に動く必要があるので、web グループの先頭に入れる（bootstrap/app.php）
 *   Octane のようにプロセスが動き続けても前のリクエストの設定が残らないよう、カメラ以外のリクエストでは元の値に戻す
 */
final readonly class UseCameraSessionCookie
{
    public function __construct(private Config $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        // 書き換える前の値（はじめて動いたときに覚えておく）
        if (! $this->config->has('session.web_cookie')) {
            $this->config->set('session.web_cookie', $this->config->get('session.cookie'));
            $this->config->set('session.web_domain', $this->config->get('session.domain'));
        }

        $isCamera = $request->is('camera', 'camera/*');
        $cameraDomain = $this->config->get('session.camera_domain');

        $this->config->set('session.cookie', $isCamera
            ? $this->config->get('session.camera_cookie')
            : $this->config->get('session.web_cookie'));
        $this->config->set('session.domain', $isCamera && is_string($cameraDomain) && $cameraDomain !== ''
            ? $cameraDomain
            : $this->config->get('session.web_domain'));

        return $next($request);
    }
}
