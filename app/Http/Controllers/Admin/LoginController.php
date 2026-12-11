<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Auth\LoginAttempts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// 管理者のログイン・ログアウト
//   パスワードの間違いは、ルートの throttle:login（ログインID＋IP ごと）に加えて、ログインIDごとにも数える（LoginAttempts）
//   管理者はすべての顔写真を見られるので、接続元を替えながら試し続けられないようにする
//   学内の接続元だけに絞るときは、.env の ADMIN_ALLOWED_IPS（RestrictAdminIps）
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login', [
            'title' => '管理者ログイン',
            'action' => route('admin.login'),
            'otherLink' => ['label' => '教師の方はこちら', 'url' => route('teacher.login')],
        ]);
    }

    public function login(Request $request, LoginAttempts $attempts): RedirectResponse
    {
        $credentials = $request->validate([
            'login_id' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ]);

        $attempts->ensureCanTry('admin', $credentials['login_id']);

        if (! Auth::guard('admin')->attempt($credentials, $request->boolean('remember'))) {
            $attempts->failed('admin', $credentials['login_id']);

            return back()
                ->withErrors(['login_id' => 'ログインIDまたはパスワードが違います。'])
                ->onlyInput('login_id');
        }

        $attempts->succeeded('admin', $credentials['login_id']);
        $request->session()->regenerate();

        // ログイン前に開こうとしていた管理者の画面があればそこへ、なければ生徒一覧へ
        return $this->redirectAfterLogin($request, 'admin', route('admin.students.index'));
    }

    // 管理者のログインだけを終わらせる（session()->invalidate() はしない）
    //   同じブラウザで教師としてログインしていても、そちらは消さない。
    //   セッションID と CSRF トークンは作り直す（ログアウトの前の値を使い回させない）
    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('admin')->logout();
        $request->session()->regenerate(true); // 前のセッションID の行は消す
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}