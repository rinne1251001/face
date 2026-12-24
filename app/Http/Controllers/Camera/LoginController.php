<?php

declare(strict_types=1);

namespace App\Http\Controllers\Camera;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\KnownDevices;
use App\Services\Auth\LoginAttempts;
use App\Services\CameraUnlock;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// カメラのログイン・ログアウト
//   パスワードの間違いは、ルートの throttle:login（ログインID＋IP ごと）に加えて、
//   ログインID＋接続元ごと（少なめ）と、ログインIDごと（多め）にも数える（LoginAttempts）
//   カメラのセッションがあれば受付を送れるので、接続元を替えながら試し続けられないようにする
//   （カメラの画面のパスワード確認の間違いは、別に数える（CameraUnlock）。教室でわざと間違えても、ここでのログインは止まらない）
//   受付の状態（受付の方法・一時停止）はカメラの行にあるので、ログインとログアウトのときに、ふだんの受付に戻す
//   （以前はセッションに入れていたので、ログインし直すと、ふだんの受付に戻っていた。その動きに合わせる）
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login', [
            'title' => 'カメラログイン',
            'action' => route('camera.login'),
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
        $device = $devices->find($request, 'camera', $credentials['login_id']);
        $attempts->attempt('camera', $credentials['login_id'], $ip, device: $device);

        // can_login が false のカメラは、IDとパスワードが合っていてもログインできない
        //   ログイン状態は、いつも保持する（remember）。教室のカメラのそばには、ログインし直す人がいない
        //     保持しないと、回線が切れて SESSION_LIFETIME（120分）を過ぎたあと、つながってもログイン画面で止まり、端末にためた受付を送れない
        //     （日付が変わる・max_delayed_seconds を過ぎると、期限切れで記録できなくなる）
        //     やめさせるとき：画面のログアウト（パスワードがいる）・「ログインできる」を外す・カメラのパスワードを変える
        if (! Auth::guard('camera')->attempt($credentials + ['can_login' => true], remember: true)) {
            return back()
                ->withErrors(['login_id' => 'ログインIDまたはパスワードが違います。'])
                ->onlyInput('login_id');
        }

        $attempts->succeeded('camera', $credentials['login_id'], $ip, $device);
        $devices->remember($request, 'camera', $credentials['login_id']); // 次からは、この端末の枠で数える
        $request->session()->regenerate();

        /** @var \App\Models\Camera $camera */
        $camera = Auth::guard('camera')->user();
        $camera->resetCheckinState(); // ふだんの受付（入校証＋顔認証・受付中）から始める

        // ログイン前に開こうとしていたカメラの画面があればそこへ、なければカメラホームへ
        return $this->redirectAfterLogin($request, 'camera', route('camera.match'));
    }

    // ログアウトするときも、パスワードを入れる（生徒がログアウトできないように。CameraUnlock を参照）
    // カメラの画面からは JavaScript で送られてくるので、ログイン画面の URL を JSON で返す
    // カメラのログインだけを終わらせる（session()->invalidate() はしない。カメラのセッションは別のクッキー：UseCameraSessionCookie）
    // このログインで出した使い捨ての値のうち、まだ使われていないものは失効させる（ChallengeIssuer::revokeLogin()）
    //   （カメラの画面は、ログアウトのあとで端末にためた値を消している。サーバーでも数えないようにして、次のログインで値をもらえるようにする）
    public function logout(Request $request, CameraUnlock $unlock, ChallengeIssuer $issuer, CheckinTime $checkinTime): RedirectResponse|JsonResponse
    {
        /** @var \App\Models\Camera $camera */
        $camera = $request->user('camera');
        $unlock->check($request, $camera);

        $issuer->revokeLogin(['camera_id' => $camera->id], $request->session(), 'camera', $checkinTime->now());
        $camera->resetCheckinState(); // 受付の状態は、ふだんの受付に戻す
        Auth::guard('camera')->logout();
        $request->session()->regenerate(true); // 前のセッションID の行は消す
        $request->session()->regenerateToken();

        return $request->expectsJson()
            ? response()->json(['redirect' => route('camera.login')])
            : redirect()->route('camera.login');
    }
}
