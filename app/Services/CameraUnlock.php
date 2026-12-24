<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\Camera;
use App\Models\Teacher;
use App\Services\Auth\KnownDevices;
use App\Services\Auth\LoginAttempts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

// カメラの画面で「ログアウト・受付一時停止・顔認証のみ・入校証のみ」を押したときの、パスワードの確認
//   次のどちらかが合っていれば通す
//     ・ログインIDを空にして（またはカメラのログインIDで）、このカメラのパスワード
//     ・先生のログインIDとパスワード（ログインできない設定の先生は通さない）
//   ログインIDの形は、数える前に確かめる（ログイン画面と同じ。書き方を替えて、回数の制限をすり抜けられないように。LoginRequest）
//   間違いの数え方（どれも、パスワードを確かめる前に1回分を先に数え、数えたあとで上限を超えていたら断る）
//     先に数えるので、同時に何回送られても、上限を超えた分は確かめずに断る（合っていたら数え直す）
//     ・カメラごと・IPアドレスごと：decaySeconds 秒に maxAttempts 回まで（config/school.php の camera_unlock）
//     ・ログインID＋接続元ごと・ログインIDごと：ログイン画面とは別に数える（LoginAttempts の kiosk。config/school.php の password_attempts.kiosk）
//       教室の端末は生徒も触れるので、わざと間違えても、先生の職員用ログイン・カメラのログインは止まらないようにする。
//       教室のカメラを何台も回って、同じ先生のパスワードを試し続けることはできない（台数にかかわらず、ログインIDごとに数える）
//     ・ログイン画面のほうで止まっている（間違いが続いた）ログインIDは、ここでも受け付けない
//       （ログイン画面で止められた分を、教室の端末で試し続けられないように。ここでの試行は、ログイン画面の数には入れない。
//        LoginAttempts::ensureNotLocked() で、数えずに確かめる）
final readonly class CameraUnlock
{
    public function __construct(
        private LoginAttempts $attempts,
        private KnownDevices $devices, // ログインしたことがある端末（ログイン画面のほうの数え方を見るとき）
        private int $maxAttempts,  // カメラごと・IP ごとに、decaySeconds 秒の間に間違えてよい回数
        private int $decaySeconds,
    ) {}

    // 合っていなければ ValidationException（画面には「ログインIDまたはパスワードが違います。」）
    public function check(Request $request, Camera $camera): void
    {
        $request->validate([
            'login_id' => ['nullable', 'string', 'max:50', 'regex:'.LoginRequest::LOGIN_ID_PATTERN],
            'password' => ['required', 'string'],
        ], [
            'login_id.regex' => LoginRequest::LOGIN_ID_MESSAGE,
            'password.required' => 'パスワードを入力してください。',
        ]);

        // カメラごと・IPアドレスごとに、この1回を先に数える（数えたあとで上限を超えていたら断る。合っていたら数え直す）
        $key = 'camera-unlock:'.$camera->id.'|'.$request->ip();
        if (RateLimiter::increment($key, $this->decaySeconds) > $this->maxAttempts) {
            throw ValidationException::withMessages([
                'password' => '間違いが続いたため、'.RateLimiter::availableIn($key).'秒後にもう一度入力してください。',
            ]);
        }

        $loginId = (string) $request->input('login_id');
        $password = (string) $request->input('password');
        $isCamera = $loginId === '' || $loginId === $camera->login_id;

        // ログイン画面の数え方（カメラのパスワードならカメラのログインID、先生のパスワードなら先生のログインID）
        [$loginGuard, $countedId] = $isCamera ? ['camera', $camera->login_id] : ['teacher', $loginId];
        // 教室の端末での間違いは、ログイン画面とは別に数える（同じログインIDでも、カメラと先生で混ざらないように種類を付ける）
        $kioskId = "{$loginGuard}:{$countedId}";

        // 確かめる前に止める：ログイン画面で止まっている（数えずに確かめる）か、教室の端末での試行が続いたログインID（先に数える）
        $ip = (string) $request->ip();
        //   この端末でログインしたことがあるログインID（ふつうは、このカメラ）なら、その端末の枠を見る（ほかの端末からの間違いでは止めない）
        $this->attempts->ensureNotLocked($loginGuard, $countedId, $ip, 'password', $this->devices->find($request, $loginGuard, $countedId));
        $this->attempts->attempt('kiosk', $kioskId, $ip, 'password');

        $matches = $isCamera
            ? Hash::check($password, $camera->password)
            : $this->teacherMatches($loginId, $password);

        if (! $matches) {
            throw ValidationException::withMessages(['password' => 'ログインIDまたはパスワードが違います。']);
        }

        RateLimiter::clear($key);
        $this->attempts->succeeded('kiosk', $kioskId, $ip);
    }

    // 先生のログインIDとパスワード（ログインできない設定の先生は通さない）
    private function teacherMatches(string $loginId, string $password): bool
    {
        $teacher = Teacher::where('login_id', $loginId)->first();

        return $teacher !== null && $teacher->canLogin() && Hash::check($password, $teacher->password);
    }
}
