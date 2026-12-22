<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

// ログイン中のカメラが「ログインできない」設定になったら、その場でログアウトさせる
// （ログインの画面では止めているが、すでにログインしているカメラや「ログイン状態を保持する」のカメラのため）
class EnsureCameraCanLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        $camera = $request->user('camera');

        if ($camera !== null && ! $camera->can_login) {
            // カメラのログインだけを終わらせる（同じブラウザで管理者・教師としてログインしていても、そちらは消さない）
            Auth::guard('camera')->logout();
            $request->session()->regenerateToken();

            return redirect()->route('camera.login')
                ->withErrors(['login_id' => 'このカメラは、ログインできない設定になりました。管理者に確認してください。']);
        }

        return $next($request);
    }
}
