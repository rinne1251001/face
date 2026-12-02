<?php

namespace App\Http\Controllers\Camera;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// カメラのログイン・ログアウト
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login', [
            'title' => 'カメラログイン',
            'action' => route('camera.login'),
        ],
        );
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'login_id' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ]);

        // can_login が false のカメラは、IDとパスワードが合っていてもログインできない
        if (! Auth::guard('camera')->attempt($credentials + ['can_login' => true], $request->boolean('remember'))) {
            return back()
                ->withErrors(['login_id' => 'ログインIDまたはパスワードが違います。'])
                ->onlyInput('login_id');
        }

        $request->session()->regenerate();

        // ログイン前に開こうとしていたカメラの画面があればそこへ、なければカメラホームへ
        return $this->redirectAfterLogin($request, 'camera', route('camera.match'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('camera')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('camera.login');
    }
}