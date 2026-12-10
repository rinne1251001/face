<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Cache\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * 教師のパスワードの間違いを、ログインIDごとに数える（config/school.php の teacher_password_attempts）
 *   教師のログイン画面（Teacher\LoginController）と、カメラの画面のパスワード確認（CameraUnlock）で、同じ数を使う。
 *   ルートの throttle:login（ログインID＋IP ごと）やカメラごとの回数とは別に数えるので、
 *   教室のカメラを何台も回ったり、パソコンを替えたりしても、合わせて max 回で止まる
 */
final readonly class LoginAttempts
{
    public function __construct(
        private RateLimiter $limiter,
        private int $maxAttempts,
        private int $decaySeconds,
    ) {}

    // 止めている間なら ValidationException（$field のエラーにする）
    public function ensureTeacherCanTry(string $loginId, string $field = 'login_id'): void
    {
        $key = $this->teacherKey($loginId);
        if ($this->limiter->tooManyAttempts($key, $this->maxAttempts)) {
            $minutes = (int) ceil($this->limiter->availableIn($key) / 60);

            throw ValidationException::withMessages([
                $field => "パスワードの間違いが続いたため、このログインIDは{$minutes}分ほど使えません。",
            ]);
        }
    }

    public function teacherFailed(string $loginId): void
    {
        $this->limiter->hit($this->teacherKey($loginId), $this->decaySeconds);
    }

    public function teacherSucceeded(string $loginId): void
    {
        $this->limiter->clear($this->teacherKey($loginId));
    }

    private function teacherKey(string $loginId): string
    {
        return 'teacher-password:'.mb_strtolower(trim($loginId));
    }
}