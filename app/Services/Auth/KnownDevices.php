<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Contracts\Cookie\QueueingFactory as CookieJar;
use Illuminate\Http\Request;

/**
 * ログインしたことがある端末を、クッキーで見分ける（config/school.php の known_devices）
 *   学校の中では、みんなが同じ接続元（IP）になることがある。接続元だけで数えると、同じ Wi-Fi のだれかが
 *   わざと間違え続けるだけで、本人もその学校からログインできなくなる。
 *   そこで、そのログインIDでログインしたことがある端末は、ほかの端末と別の枠で数える（LoginAttempts・throttle:login）
 *
 *   クッキーの中身 … 端末の乱数と、この端末でログインしたことがあるログインIDの一覧（種類とログインIDのハッシュ。新しい順に MAX_LOGINS 件）
 *     職員室の共用のパソコンのように、1台を何人かで使うことがあるので、1つの端末に何人分も持てるようにする
 *     Laravel がクッキーを暗号化して改ざん防止の印（MAC）を付ける（EncryptCookies）ので、鍵（APP_KEY）を知らなければ、
 *     作ることも、ほかのログインIDを書き足すこともできない
 *   このクッキーだけではログインできない（パスワードは、いつもどおり確かめる）。盗まれても、増えるのは、
 *   その端末の枠（password_attempts の max 回）で試せる分だけ
 *   出席URLで、出席したことがあるブラウザを見分けるのにも使う（App\Services\Checkin\KnownStudentBrowser。ログインIDの代わりに、学籍番号）
 *   はじめて使う端末・クッキーを消した端末は、これまでどおり、接続元ごと・ログインIDごとに数える
 */
final readonly class KnownDevices
{
    public const COOKIE = 'known-device';

    private const MAX_LOGINS = 20;

    private const ID_PATTERN = '/^[0-9a-f]{32}$/D';

    /** @param  int  $days  クッキーを残す日数（ログインするたびに延びる） */
    public function __construct(
        private CookieJar $cookies,
        private int $days,
    ) {}

    /**
     * この端末で、このログインIDのログインに成功したことがあれば、回数を数えるための目印（なければ null）
     *   目印は、端末とログインIDの組み合わせごとに違う（同じ端末のほかの人の間違いとは、混ざらない）
     *
     * @param  string  $guard  teacher・admin・camera、または remote（出席URL。$loginId は学籍番号。KnownStudentBrowser）
     */
    public function find(Request $request, string $guard, string $loginId): ?string
    {
        [$id, $logins] = $this->read($request);
        $login = self::loginHash($guard, $loginId);

        return $id !== null && in_array($login, $logins, true) ? hash('sha256', "{$id}|{$login}") : null;
    }

    // ログインに成功した：この端末に、このログインIDを覚えさせる（返事にクッキーを付ける）
    public function remember(Request $request, string $guard, string $loginId): void
    {
        [$id, $logins] = $this->read($request);
        $login = self::loginHash($guard, $loginId);
        $logins = array_slice([$login, ...array_values(array_diff($logins, [$login]))], 0, self::MAX_LOGINS);

        $this->cookies->queue($this->cookies->make(
            self::COOKIE,
            json_encode(['id' => $id ?? bin2hex(random_bytes(16)), 'logins' => $logins], JSON_THROW_ON_ERROR),
            $this->days * 24 * 60,
        ));
    }

    /**
     * クッキーの中身（ない・形が違うときは、端末の乱数が null）
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private function read(Request $request): array
    {
        $value = $request->cookie(self::COOKIE);
        $data = is_string($value) ? json_decode($value, true) : null;
        $id = is_array($data) ? ($data['id'] ?? null) : null;
        if (! is_array($data) || ! is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
            return [null, []];
        }

        return [$id, array_values(array_filter((array) ($data['logins'] ?? []), is_string(...)))];
    }

    // 大文字・小文字と前後の空白を区別しない（LoginAttempts と同じ）
    private static function loginHash(string $guard, string $loginId): string
    {
        return substr(hash('sha256', "{$guard}|".LoginAttempts::normalize($loginId)), 0, 32);
    }
}
