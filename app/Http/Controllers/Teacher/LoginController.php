<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Services\Auth\LoginAttempts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// 教師のログイン・ログアウト
//   パスワードの間違いは、ルートの throttle:login（ログインID＋IP ごと）に加えて、
//   ログインIDごとにも数える（カメラの画面のパスワード確認と同じ数。LoginAttempts）
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login', [
            'title' => '教師ログイン',
            'action' => route('teacher.login'),
            'otherLink' => ['label' => '管理者の方はこちら', 'url' => route('admin.login')],
        ]);
    }

    public function login(Request $request, LoginAttempts $attempts): RedirectResponse
    {
        $credentials = $request->validate([
            'login_id' => [
                'required',
                'string',
                'max:50',
                'regex:/^[a-zA-Z0-9_-]+$/',
            ],
            'password' => ['required', 'string'],
        ], [
            'login_id.regex' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください。',
        ]);

        $attempts->ensureCanTry('teacher', $credentials['login_id']);

        // can_login が false の教師は、IDとパスワードが合っていてもログインできない
        if (! Auth::guard('teacher')->attempt($credentials + ['can_login' => true], $request->boolean('remember'))) {
            $attempts->failed('teacher', $credentials['login_id']);

            return back()
                ->withErrors(['login_id' => 'ログインIDまたはパスワードが違います。'])
                ->onlyInput('login_id');
        }

        $attempts->succeeded('teacher', $credentials['login_id']);
        $request->session()->regenerate();

        // ログイン前に開こうとしていた教師の画面があればそこへ、なければ教師ホームへ
        return $this->redirectAfterLogin($request, 'teacher', route('teacher.dashboard'));
    }

    // 教師のログインだけを終わらせる（session()->invalidate() はしない）
    //   同じブラウザで管理者としてログインしていても、そちらは消さない。
    //   セッションID と CSRF トークンは作り直す（ログアウトの前の値を使い回させない）
    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('teacher')->logout();
        $request->session()->regenerate(true); // 前のセッションID の行は消す
        $request->session()->regenerateToken();

        return redirect()->route('teacher.login');
    }
}