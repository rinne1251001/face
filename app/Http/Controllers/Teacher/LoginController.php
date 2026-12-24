<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TeacherLoginRequest;
use App\Models\Teacher;
use App\Services\Auth\KnownDevices;
use App\Services\Auth\LoginAttempts;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinTime;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// 教師のログイン・ログアウト
//   パスワードの間違いは、ルートの throttle:login（ログインID＋IP ごと）に加えて、
//   ログインID＋接続元ごと（少なめ）と、ログインIDごと（多め）にも数える（カメラの画面のパスワード確認と同じ数。LoginAttempts）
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

    // 入力のチェックは TeacherLoginRequest（ログインID・パスワードが空でないか・ログインIDの形）
    public function login(TeacherLoginRequest $request, LoginAttempts $attempts, KnownDevices $devices): RedirectResponse
    {
        $credentials = $request->credentials();
        $ip = (string) $request->ip(); // 接続元（パスワードの試行を、ログインID＋接続元ごとにも数える）

        // パスワードを確かめる前に、この1回を数える（数えたあとで上限を超えていたら、ここで断る。合っていたら数え直す）
        //   先に数えるので、同時に何回送られても、上限を超えた分は確かめずに断る（LoginAttempts::attempt()）
        //   このログインIDでログインしたことがある端末なら、その端末の枠で数える（KnownDevices。同じ学校の回線のだれかが間違え続けても、止まらない）
        $device = $devices->find($request, 'teacher', $credentials['login_id']);
        $attempts->attempt('teacher', $credentials['login_id'], $ip, device: $device);

        // ログインできない設定・ログインできなくなる日を過ぎた教師は、IDとパスワードが合っていてもログインできない（Teacher::canLogin()）
        $canLogin = static fn (Authenticatable $teacher): bool => $teacher instanceof Teacher && $teacher->canLogin();
        if (! Auth::guard('teacher')->attemptWhen($credentials, $canLogin, $request->boolean('remember'))) {
            return back()
                ->withErrors(['login_id' => 'ログインIDまたはパスワードが違います。'])
                ->onlyInput('login_id');
        }

        $attempts->succeeded('teacher', $credentials['login_id'], $ip, $device);
        $devices->remember($request, 'teacher', $credentials['login_id']); // 次からは、この端末の枠で数える
        $request->session()->regenerate();

        // ログイン前に開こうとしていた教師の画面があればそこへ、なければ教師ホームへ
        return $this->redirectAfterLogin($request, 'teacher', route('teacher.dashboard'));
    }

    // 教師のログインだけを終わらせる（session()->invalidate() はしない）
    //   同じブラウザで管理者としてログインしていても、そちらは消さない。
    //   セッションID と CSRF トークンは作り直す（ログアウトの前の値を使い回させない）
    //   このログインで受付の画面に出した使い捨ての値のうち、まだ使われていないものは失効させる（ChallengeIssuer::revokeLogin()）
    //   （ブラウザにためた値は、ログアウトのときに app.js が消している。サーバーでも数えないようにして、次のログインで値をもらえるようにする）
    public function logout(Request $request, ChallengeIssuer $issuer, CheckinTime $checkinTime): RedirectResponse
    {
        $teacher = $request->user('teacher');
        if ($teacher instanceof Teacher) {
            $issuer->revokeLogin(['teacher_id' => $teacher->id], $request->session(), 'teacher', $checkinTime->now());
        }

        Auth::guard('teacher')->logout();
        $request->session()->regenerate(true); // 前のセッションID の行は消す
        $request->session()->regenerateToken();

        return redirect()->route('teacher.login');
    }
}
