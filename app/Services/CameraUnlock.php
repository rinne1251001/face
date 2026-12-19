<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Camera;
use App\Models\Teacher;
use App\Services\Auth\LoginAttempts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

// カメラの画面で「ログアウト・受付一時停止・顔認証のみ・入校証のみ」を押したときの、パスワードの確認
//   次のどちらかが合っていれば通す
//     ・ログインIDを空にして（またはカメラのログインIDで）、このカメラのパスワード
//     ・先生のログインIDとパスワード（ログインできない設定の先生は通さない）
//   間違いの数え方
//     ・カメラごと・IPアドレスごと：decaySeconds 秒に maxAttempts 回まで（合っていたら数え直す。config/school.php の camera_unlock）
//     ・ログインID＋接続元ごと・ログインIDごと：ログイン画面とは別に数える（LoginAttempts の kiosk。config/school.php の password_attempts.kiosk）
//       教室の端末は生徒も触れるので、わざと間違えても、先生の職員用ログイン・カメラのログインは止まらないようにする。
//       教室のカメラを何台も回って、同じ先生のパスワードを試し続けることはできない（台数にかかわらず、ログインIDごとに数える）
//     ・ログイン画面のほうで止まっている（間違いが続いた）ログインIDは、ここでも受け付けない
//       （ログイン画面で止められた分を、教室の端末で試し続けられないように。ここでの間違いは、ログイン画面の数には入れない）
final readonly class CameraUnlock
{
    public function __construct(
        private LoginAttempts $attempts,
        private int $maxAttempts,  // カメラごと・IP ごとに、decaySeconds 秒の間に間違えてよい回数
        private int $decaySeconds,
    ) {}

    // 合っていなければ ValidationException（画面には「ログインIDまたはパスワードが違います。」）
    public function check(Request $request, Camera $camera): void
    {
        $request->validate([
            'login_id' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ], ['password.required' => 'パスワードを入力してください。']);

        // カメラごと・IPアドレスごとに、間違えた回数を数える
        $key = 'camera-unlock:'.$camera->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, $this->maxAttempts)) {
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

        // 確かめる前に止める：ログイン画面で止まっているか、教室の端末での間違いが続いたログインID
        $ip = (string) $request->ip();
        $this->attempts->ensureCanTry($loginGuard, $countedId, $ip, 'password');
        $this->attempts->ensureCanTry('kiosk', $kioskId, $ip, 'password');

        $matches = $isCamera
            ? Hash::check($password, $camera->password)
            : $this->teacherMatches($loginId, $password);

        if (! $matches) {
            RateLimiter::hit($key, $this->decaySeconds);
            $this->attempts->failed('kiosk', $kioskId, $ip);
            throw ValidationException::withMessages(['password' => 'ログインIDまたはパスワードが違います。']);
        }

        RateLimiter::clear($key);
        $this->attempts->succeeded('kiosk', $kioskId, $ip);
    }

    // 先生のログインIDとパスワード（ログインできない設定の先生は通さない）
    private function teacherMatches(string $loginId, string $password): bool
    {
        $teacher = Teacher::where('login_id', $loginId)->first();

        return $teacher !== null && $teacher->can_login && Hash::check($password, $teacher->password);
    }
}