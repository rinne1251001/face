<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Cache\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * パスワードの試行を数える（config/school.php の password_attempts）
 *   2つの数え方で数え、どちらかが回数を超えたら、decay_seconds 秒たつまで受け付けない
 *     ・ログインID ＋ 接続元（IP）ごと：max 回（少なめ）
 *       わざと間違えて止めても、止まるのはその接続元からだけ（ほかの場所の本人は、そのままログインできる）
 *     ・ログインIDごと（接続元をまとめて）：max_per_id 回（多め）
 *       接続元を替えながら試し続けても、合わせて max_per_id 回で止まる（総当たりには、たくさんの接続元が要る）
 *   先に数えてから確かめる（attempt()。パスワードを確かめる前に1回分を足し、足したあとの回数が上限を超えていたら断る）
 *     「確かめる → 間違えたら足す」の順だと、同時に送られた試行が、どれも足される前の回数で確かめられて、
 *     上限を超えて試せてしまう。先に足せば、同時に送っても、上限を超えた分は断られる
 *     （足す処理が不可分な場所で数えること。config/cache.php の limiter。file では同時に足した分が消えることがある）
 *     合っていたら、両方とも数え直す（succeeded()）
 *   数える順番：接続元（ログインID＋IP）を先に数え、そこで止まった試行は、ログインIDごとのほうには数えない
 *     両方を必ず数えると、1つの接続元から max_per_id 回送り続けるだけで、ほかの場所の本人までログインできなくなる
 *     （止まった試行はパスワードを確かめていないので、総当たりの回数に数えなくてよい）
 *   ログインしたことがある端末（KnownDevices。$device）は、上の2つとは別に、端末ごとに max 回まで数える
 *     学校の中では、みんなが同じ接続元（IP）になることがあり、同じ Wi-Fi のだれかがわざと間違え続けると、
 *     1つ目の枠で、本人もその学校からログインできなくなる。端末ごとの枠は、ほかの端末からの間違いでは止まらない
 *     逆に、その端末での間違いは、上の2つには数えない（合っていても、上の2つは数え直さない。ほかの端末から続いている総当たりの分を消さないため）
 *   ルートの throttle:login（ログインID＋IP ごとの、1分あたりの回数）とは別に数える
 *   guard（teacher・admin・camera・kiosk）ごとに別々に数える（同じログインIDでも、教師と管理者の回数は混ざらない）
 *     teacher … 教師のログイン画面（Teacher\LoginController）
 *     admin   … 管理者のログイン画面（Admin\LoginController）
 *     camera  … カメラのログイン画面（Camera\LoginController）
 *     kiosk   … 教室のカメラの画面のパスワード確認（CameraUnlock。ログインIDは「teacher:先生のID」「camera:カメラのID」）
 *               教室の端末は生徒も触れるので、ここでの間違いでログイン画面（teacher・camera）は止めない
 *               ログイン画面で止まっているかは、数えずに確かめる（ensureNotLocked()）
 *   接続元は $request->ip()。リバースプロキシの後ろに置くときは、.env の TRUSTED_PROXIES に、プロキシの IP を書く（config/trustedproxy.php）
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
     * これから試す1回を先に数える。数えたあとの回数が上限を超えていたら ValidationException（$field のエラーにする）
     *   パスワードを確かめる前に呼ぶ。合っていたら succeeded() で数え直す
     *
     * @param  'teacher'|'admin'|'camera'|'kiosk'  $guard
     * @param  string|null  $device  このログインIDでログインしたことがある端末の目印（KnownDevices::find()。なければ null）
     *
     * @throws ValidationException
     */
    public function attempt(string $guard, string $loginId, string $ip, string $field = 'login_id', ?string $device = null): void
    {
        $limit = $this->limit($guard);

        // 0. ログインしたことがある端末：その端末の枠だけで数える（1 と 2 で止まっていても、この端末からは試せる）
        if ($device !== null) {
            $deviceKey = $this->deviceKey($guard, $device);
            if ($this->limiter->increment($deviceKey, $limit['decay_seconds']) > $limit['max']) {
                throw $this->lockedOutByDevice($deviceKey, $field);
            }

            return;
        }

        // 1. ログインID ＋ 接続元ごと（この接続元から試すときだけ止める）
        //    止まったら、ここで終わる（ログインIDごとの回数は増やさない。ほかの場所の本人を締め出さないため）
        //    止める時間は、最初の1回から decay_seconds 秒（止めている間の試行も数えるが、止める時間は延びない）
        $ipKey = $this->ipKey($guard, $loginId, $ip);
        if ($this->limiter->increment($ipKey, $limit['decay_seconds']) > $limit['max']) {
            throw $this->lockedOutByIp($ipKey, $field);
        }

        // 2. ログインIDごと（どこから試しても止める。接続元を替えながら試し続けた分だけが、ここに数えられる）
        $idKey = $this->idKey($guard, $loginId);
        if ($this->limiter->increment($idKey, $limit['decay_seconds']) > $limit['max_per_id']) {
            throw $this->lockedOutById($idKey, $field);
        }
    }

    /**
     * 数えずに、止めている間か確かめる（止めている間なら ValidationException）
     *   ほかの guard の数え方を見るときに使う（教室の端末のパスワード確認で、ログイン画面のほうで止まっていないか。CameraUnlock）
     *
     * @param  'teacher'|'admin'|'camera'|'kiosk'  $guard
     * @param  string|null  $device  attempt() と同じ（ログインしたことがある端末なら、その端末の枠だけを見る）
     *
     * @throws ValidationException
     */
    public function ensureNotLocked(string $guard, string $loginId, string $ip, string $field = 'login_id', ?string $device = null): void
    {
        $limit = $this->limit($guard);

        if ($device !== null) {
            $deviceKey = $this->deviceKey($guard, $device);
            if ($this->limiter->tooManyAttempts($deviceKey, $limit['max'])) {
                throw $this->lockedOutByDevice($deviceKey, $field);
            }

            return;
        }

        $idKey = $this->idKey($guard, $loginId);
        if ($this->limiter->tooManyAttempts($idKey, $limit['max_per_id'])) {
            throw $this->lockedOutById($idKey, $field);
        }

        $ipKey = $this->ipKey($guard, $loginId, $ip);
        if ($this->limiter->tooManyAttempts($ipKey, $limit['max'])) {
            throw $this->lockedOutByIp($ipKey, $field);
        }
    }

    /**
     * 合っていたら、数え直す（ログインしたことがある端末なら、その端末の枠だけ。そうでなければ、接続元ごととログインIDごとの両方）
     *
     * @param  'teacher'|'admin'|'camera'|'kiosk'  $guard
     * @param  string|null  $device  attempt() に渡したものと同じ
     */
    public function succeeded(string $guard, string $loginId, string $ip, ?string $device = null): void
    {
        if ($device !== null) {
            $this->limiter->clear($this->deviceKey($guard, $device));

            return;
        }

        $this->limiter->clear($this->idKey($guard, $loginId));
        $this->limiter->clear($this->ipKey($guard, $loginId, $ip));
    }

    private function lockedOutById(string $idKey, string $field): ValidationException
    {
        return ValidationException::withMessages([
            $field => "パスワードの間違いが続いたため、このログインIDは{$this->minutes($idKey)}分ほど使えません。",
        ]);
    }

    private function lockedOutByIp(string $ipKey, string $field): ValidationException
    {
        return ValidationException::withMessages([
            $field => "パスワードの間違いが続いたため、この接続元からは、このログインIDを{$this->minutes($ipKey)}分ほど使えません。",
        ]);
    }

    private function lockedOutByDevice(string $deviceKey, string $field): ValidationException
    {
        return ValidationException::withMessages([
            $field => "パスワードの間違いが続いたため、この端末からは、このログインIDを{$this->minutes($deviceKey)}分ほど使えません。",
        ]);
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

    // 目印は KnownDevices がハッシュにしたもの（端末とログインIDの組み合わせごとに違う）
    private function deviceKey(string $guard, string $device): string
    {
        return "password-attempts:{$guard}:device:{$device}";
    }

    // ログインIDのそろえ方（KnownDevices でも使う）
    public static function normalize(string $loginId): string
    {
        return mb_strtolower(trim($loginId));
    }
}
