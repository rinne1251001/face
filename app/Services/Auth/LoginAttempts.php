<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Cache\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * パスワードの間違いを数える（config/school.php の password_attempts）
 *   2つの数え方で数え、どちらかが回数を超えたら、decay_seconds 秒たつまで受け付けない
 *     ・ログインID ＋ 接続元（IP）ごと：max 回（少なめ）
 *       わざと間違えて止めても、止まるのはその接続元からだけ（ほかの場所の本人は、そのままログインできる）
 *     ・ログインIDごと（接続元をまとめて）：max_per_id 回（多め）
 *       接続元を替えながら試し続けても、合わせて max_per_id 回で止まる（総当たりには、たくさんの接続元が要る）
 *   ルートの throttle:login（ログインID＋IP ごとの、1分あたりの回数）とは別に数える
 *   guard（teacher・admin・camera・kiosk）ごとに別々に数える（同じログインIDでも、教師と管理者の回数は混ざらない）
 *     teacher … 教師のログイン画面（Teacher\LoginController）
 *     admin   … 管理者のログイン画面（Admin\LoginController）
 *     camera  … カメラのログイン画面（Camera\LoginController）
 *     kiosk   … 教室のカメラの画面のパスワード確認（CameraUnlock。ログインIDは「teacher:先生のID」「camera:カメラのID」）
 *               教室の端末は生徒も触れるので、ここでの間違いでログイン画面（teacher・camera）は止めない
 *   接続元は $request->ip()。リバースプロキシの後ろに置くときは、bootstrap/app.php の trustProxies を設定する
 *   （でないと、すべての接続元がプロキシの IP になり、ログインID＋接続元の数え方がログインIDごとと同じになる）
 */
final readonly class LoginAttempts
{
    /**
     * @param  array<string, array{max: int, max_per_id: int, decay_seconds: int}>  $limits  guard => 回数と、止める秒数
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
    public function ensureCanTry(string $guard, string $loginId, string $ip, string $field = 'login_id'): void
    {
        $limit = $this->limit($guard);

        // ログインIDごと（どこから試しても止める）
        $idKey = $this->idKey($guard, $loginId);
        if ($this->limiter->tooManyAttempts($idKey, $limit['max_per_id'])) {
            throw ValidationException::withMessages([
                $field => "パスワードの間違いが続いたため、このログインIDは{$this->minutes($idKey)}分ほど使えません。",
            ]);
        }

        // ログインID ＋ 接続元ごと（この接続元から試すときだけ止める）
        $ipKey = $this->ipKey($guard, $loginId, $ip);
        if ($this->limiter->tooManyAttempts($ipKey, $limit['max'])) {
            throw ValidationException::withMessages([
                $field => "パスワードの間違いが続いたため、この接続元からは、このログインIDを{$this->minutes($ipKey)}分ほど使えません。",
            ]);
        }
    }

    /** @param  'teacher'|'admin'|'camera'|'kiosk'  $guard */
    public function failed(string $guard, string $loginId, string $ip): void
    {
        $decay = $this->limit($guard)['decay_seconds'];
        $this->limiter->hit($this->idKey($guard, $loginId), $decay);
        $this->limiter->hit($this->ipKey($guard, $loginId, $ip), $decay);
    }

    // 合っていたら、両方とも数え直す
    /** @param  'teacher'|'admin'|'camera'|'kiosk'  $guard */
    public function succeeded(string $guard, string $loginId, string $ip): void
    {
        $this->limiter->clear($this->idKey($guard, $loginId));
        $this->limiter->clear($this->ipKey($guard, $loginId, $ip));
    }

    /** @return array{max: int, max_per_id: int, decay_seconds: int} */
    private function limit(string $guard): array
    {
        return $this->limits[$guard] ?? ['max' => 10, 'max_per_id' => 50, 'decay_seconds' => 900];
    }

    // あと何分で使えるようになるか（切り上げ）
    private function minutes(string $key): int
    {
        return (int) ceil($this->limiter->availableIn($key) / 60);
    }

    // ログインIDは、大文字・小文字と前後の空白を区別しない（throttle:login と同じ）
    //   ログインID・接続元をそのままキャッシュのキーにしないように、ハッシュにする
    private function idKey(string $guard, string $loginId): string
    {
        return "password-attempts:{$guard}:".hash('sha256', self::normalize($loginId));
    }

    private function ipKey(string $guard, string $loginId, string $ip): string
    {
        return "password-attempts:{$guard}:ip:".hash('sha256', self::normalize($loginId).'|'.$ip);
    }

    private static function normalize(string $loginId): string
    {
        return mb_strtolower(trim($loginId));
    }
}