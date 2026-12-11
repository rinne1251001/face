<?php

declare(strict_types=1);

namespace App\Http\Controllers\Camera;

use App\Http\Controllers\Controller;
use App\Services\Auth\LoginAttempts;
use App\Services\CameraUnlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// カメラのログイン・ログアウト
//   パスワードの間違いは、ルートの throttle:login（ログインID＋IP ごと）に加えて、ログインIDごとにも数える（LoginAttempts）
//   カメラのセッションがあれば受付を送れるので、接続元を替えながら試し続けられないようにする
//   （カメラの画面のパスワード確認で、カメラのパスワードを間違えたときも、同じ数に入る。CameraUnlock）
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login', [
            'title' => 'カメラログイン',
            'action' => route('camera.login'),
        ]);
    }

    public function login(Request $request, LoginAttempts $attempts): RedirectResponse
    {
        $credentials = $request->validate([
            'login_id' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ]);

        $attempts->ensureCanTry('camera', $credentials['login_id']);

        // can_login が false のカメラは、IDとパスワードが合っていてもログインできない
        if (! Auth::guard('camera')->attempt($credentials + ['can_login' => true], $request->boolean('remember'))) {
            $attempts->failed('camera', $credentials['login_id']);

            return back()
                ->withErrors(['login_id' => 'ログインIDまたはパスワードが違います。'])
                ->onlyInput('login_id');
        }

        $attempts->succeeded('camera', $credentials['login_id']);
        $request->session()->regenerate();

        // ログイン前に開こうとしていたカメラの画面があればそこへ、なければカメラホームへ
        return $this->redirectAfterLogin($request, 'camera', route('camera.match'));
    }

    // ログアウトするときも、パスワードを入れる（生徒がログアウトできないように。CameraUnlock を参照）
    // カメラの画面からは JavaScript で送られてくるので、ログイン画面の URL を JSON で返す
    // カメラのログインだけを終わらせる（session()->invalidate() はしない。カメラのセッションは別のクッキー：UseCameraSessionCookie）
    public function logout(Request $request, CameraUnlock $unlock): RedirectResponse|JsonResponse
    {
        /** @var \App\Models\Camera $camera */
        $camera = $request->user('camera');
        $unlock->check($request, $camera);

        Auth::guard('camera')->logout();
        $request->session()->forget(['camera_checkin.mode', 'camera_checkin.paused']); // 受付の状態は、ふだんの受付に戻す
        $request->session()->regenerate(true); // 前のセッションID の行は消す
        $request->session()->regenerateToken();

        return $request->expectsJson()
            ? response()->json(['redirect' => route('camera.login')])
            : redirect()->route('camera.login');
    }
}