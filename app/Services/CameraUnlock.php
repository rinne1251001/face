<?php

namespace App\Services;

use App\Models\Camera;
use App\Models\Teacher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

// カメラの画面で「ログアウト・受付一時停止・顔認証のみ・入校証のみ」を押したときの、パスワードの確認
//   次のどちらかが合っていれば通す
//     ・ログインIDを空にして（またはカメラのログインIDで）、このカメラのパスワード
//     ・先生のログインIDとパスワード（ログインできない設定の先生は通さない）
//   間違いが続いたら、しばらく受け付けない（1分に5回まで。合っていたら数え直す）
class CameraUnlock
{
    private const MAX_ATTEMPTS = 5;

    // 合っていなければ ValidationException（画面には「ログインIDまたはパスワードが違います。」）
    public function check(Request $request, Camera $camera): void
    {
        $request->validate([
            'login_id' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ], ['password.required' => 'パスワードを入力してください。']);

        // カメラごと・IPアドレスごとに、間違えた回数を数える
        $key = 'camera-unlock:'.$camera->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'password' => '間違いが続いたため、'.RateLimiter::availableIn($key).'秒後にもう一度入力してください。',
            ]);
        }

        if (! $this->matches($camera, (string) $request->input('login_id'), (string) $request->input('password'))) {
            RateLimiter::hit($key, 60); // 60秒たったら、数えた回数を消す
            throw ValidationException::withMessages(['password' => 'ログインIDまたはパスワードが違います。']);
        }

        RateLimiter::clear($key);
    }

    private function matches(Camera $camera, string $loginId, string $password): bool
    {
        // ログインIDが空、またはこのカメラのログインID → このカメラのパスワード
        if ($loginId === '' || $loginId === $camera->login_id) {
            return Hash::check($password, $camera->password);
        }

        // それ以外 → 先生のログインIDとパスワード
        $teacher = Teacher::where('login_id', $loginId)->first();

        return $teacher !== null && $teacher->can_login && Hash::check($password, $teacher->password);
    }
}