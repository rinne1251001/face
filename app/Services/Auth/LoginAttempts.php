<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Cache\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * パスワードの間違いを、ログインIDごとに数える（config/school.php の password_attempts）
 *   ルートの throttle:login（ログインID＋IP ごと）とは別に数えるので、
 *   パソコンや接続元を替えながら試し続けても、合わせて max 回で止まる
 *   guard（teacher・admin・camera・kiosk）ごとに別々に数える（同じログインIDでも、教師と管理者の回数は混ざらない）
 *     teacher … 教師のログイン画面（Teacher\LoginController）
 *     admin   … 管理者のログイン画面（Admin\LoginController）
 *     camera  … カメラのログイン画面（Camera\LoginController）
 *     kiosk   … 教室のカメラの画面のパスワード確認（CameraUnlock。ログインIDは「teacher:先生のID」「camera:カメラのID」）
 *               教室の端末は生徒も触れるので、ここでの間違いでログイン画面（teacher・camera）は止めない
 *   ほかの人がわざと間違えて止めることもできるので、回数は少なすぎないようにする
 */
final readonly class LoginAttempts
{
    /**
     * @param  array<string, array{max: int, decay_seconds: int}>  $limits  guard => 回数と、止める秒数
     */
    public function __construct(
        private RateLimiter $limiter,
        private array $limits,
    ) {}

    /**
     * 止めている間なら ValidationException（$field のエラーにする）
     *
     * @param  'teacher'|'admin'|'camera'|'kiosk'  $guard
     */
    public function ensureCanTry(string $guard, string $loginId, string $field = 'login_id'): void
    {
        $key = $this->key($guard, $loginId);
        if ($this->limiter->tooManyAttempts($key, $this->limit($guard)['max'])) {
            $minutes = (int) ceil($this->limiter->availableIn($key) / 60);

            throw ValidationException::withMessages([
                $field => "パスワードの間違いが続いたため、このログインIDは{$minutes}分ほど使えません。",
            ]);
        }
    }

    /** @param  'teacher'|'admin'|'camera'|'kiosk'  $guard */
    public function failed(string $guard, string $loginId): void
    {
        $this->limiter->hit($this->key($guard, $loginId), $this->limit($guard)['decay_seconds']);
    }

    /** @param  'teacher'|'admin'|'camera'|'kiosk'  $guard */
    public function succeeded(string $guard, string $loginId): void
    {
        $this->limiter->clear($this->key($guard, $loginId));
    }

    /** @return array{max: int, decay_seconds: int} */
    private function limit(string $guard): array
    {
        return $this->limits[$guard] ?? ['max' => 10, 'decay_seconds' => 900];
    }

    // ログインIDは、大文字・小文字と前後の空白を区別しない（throttle:login と同じ）
    //   ログインIDをそのままキャッシュのキーにしないように、ハッシュにする
    private function key(string $guard, string $loginId): string
    {
        return "password-attempts:{$guard}:".hash('sha256', mb_strtolower(trim($loginId)));
    }
}