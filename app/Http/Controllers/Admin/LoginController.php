<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\KnownDevices;
use App\Services\Auth\LoginAttempts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// 管理者のログイン・ログアウト
//   パスワードの間違いは、ルートの throttle:login（ログインID＋IP ごと）に加えて、
//   ログインID＋接続元ごと（少なめ）と、ログインIDごと（多め）にも数える（LoginAttempts）
//   管理者はすべての顔写真を見られるので、接続元を替えながら試し続けられないようにする
//   開ける接続元は .env の ADMIN_ALLOWED_IPS（RestrictAdminIps。* ならどこからでも。学内だけに絞るときは学内の範囲を書く）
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

    // 入力のチェックは LoginRequest（ログインID・パスワードが空でないか）
    public function login(LoginRequest $request, LoginAttempts $attempts, KnownDevices $devices): RedirectResponse
    {
        $credentials = $request->credentials();
        $ip = (string) $request->ip(); // 接続元（パスワードの試行を、ログインID＋接続元ごとにも数える）

        // パスワードを確かめる前に、この1回を数える（数えたあとで上限を超えていたら、ここで断る。合っていたら数え直す）
        //   先に数えるので、同時に何回送られても、上限を超えた分は確かめずに断る（LoginAttempts::attempt()）
        //   このログインIDでログインしたことがある端末なら、その端末の枠で数える（KnownDevices。同じ学校の回線のだれかが間違え続けても、止まらない）
        $device = $devices->find($request, 'admin', $credentials['login_id']);
        $attempts->attempt('admin', $credentials['login_id'], $ip, device: $device);

        if (! Auth::guard('admin')->attempt($credentials, $request->boolean('remember'))) {
            return back()
                ->withErrors(['login_id' => 'ログインIDまたはパスワードが違います。'])
                ->onlyInput('login_id');
        }

        $attempts->succeeded('admin', $credentials['login_id'], $ip, $device);
        $devices->remember($request, 'admin', $credentials['login_id']); // 次からは、この端末の枠で数える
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
