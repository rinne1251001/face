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
//     ・カメラごと・IPアドレスごと：1分に5回まで（合っていたら数え直す）
//     ・先生のログインIDごと：教師のログイン画面と同じ数（LoginAttempts の teacher）。
//       教室のカメラを何台も回って、同じ先生のパスワードを試し続けることはできない
//     ・カメラのパスワードのとき：カメラのログイン画面と同じ数（LoginAttempts の camera。カメラのログインIDごと）
final readonly class CameraUnlock
{
    private const MAX_ATTEMPTS = 5;
    private const DECAY_SECONDS = 60;

    public function __construct(private LoginAttempts $attempts) {}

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

        $loginId = (string) $request->input('login_id');
        $password = (string) $request->input('password');
        $isCamera = $loginId === '' || $loginId === $camera->login_id;

        // ログイン画面と同じ数で止める（確かめる前に）
        //   カメラのパスワードならカメラのログインIDで、先生のパスワードなら先生のログインIDで数える
        [$guard, $countedId] = $isCamera ? ['camera', $camera->login_id] : ['teacher', $loginId];
        $this->attempts->ensureCanTry($guard, $countedId, 'password');

        $matches = $isCamera
            ? Hash::check($password, $camera->password)
            : $this->teacherMatches($loginId, $password);

        if (! $matches) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            $this->attempts->failed($guard, $countedId);
            throw ValidationException::withMessages(['password' => 'ログインIDまたはパスワードが違います。']);
        }

        RateLimiter::clear($key);
        $this->attempts->succeeded($guard, $countedId);
    }

    // 先生のログインIDとパスワード（ログインできない設定の先生は通さない）
    private function teacherMatches(string $loginId, string $password): bool
    {
        $teacher = Teacher::where('login_id', $loginId)->first();

        return $teacher !== null && $teacher->can_login && Hash::check($password, $teacher->password);
    }
}