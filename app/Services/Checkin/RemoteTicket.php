<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use Illuminate\Cookie\CookieJar;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * 出席URLの整理券：ブラウザごとに配る、署名付きのクッキー（config/school.php の remote_ticket）
 *   学校の中では、生徒みんなが同じ接続元（IP）から送る。接続元だけで数えると、だれか1人が送り続けるだけで、
 *   枠を使い切られて、全員が受け付けられなくなる。そこで、画面を開いたときに整理券を配って、整理券ごとに数える
 *     ・整理券がない送信 … 画面を開かずに送ってきたもの。アプリに届く前に、nginx が断る（docs/operations.md）
 *     ・整理券が同じ送信 … その整理券の枠だけを使う。送り続けても、ほかの生徒の枠は減らない
 *   学籍番号とキーワード・顔認証は、整理券があっても、いつもどおり確かめる
 *
 *   種類
 *     n … はじめての人（画面を開くともらえる。だれでももらえるので、nginx では、接続元ごとの合計でも数える）
 *     k … 出席URLで出席できたことがあるブラウザ（キーワードと顔認証を通らないともらえないので、接続元の合計では数えない）
 *
 *   中身 … 「種類.期限（UNIX 時刻）.乱数.署名」。nginx が確かめられるように、Laravel の暗号化はしない（bootstrap/app.php の encryptCookies）
 *     署名は、nginx の secure_link_md5 で確かめられる形：base64url( md5("種類.期限.乱数 秘密の値") )
 *     MD5 でも、秘密の値を後ろに付けるので長さを延ばす攻撃は効かず、前の部分はサーバーが決めた形だけなので、偽の整理券は作れない
 *     個人の情報は入っていない（乱数だけ）。生徒の記録とも結びつけない
 *   SameSite=Lax なので、ほかのサイトから送らせた POST には付かない（CSRF のトークンの代わりにもなる。RequireRemoteTicket）
 */
final readonly class RemoteTicket
{
    public const COOKIE = 'remote_ticket';

    private const PATTERN = '/^(([nk])\.([0-9]{10})\.[0-9a-f]{32})\.([A-Za-z0-9_-]{22})$/D';

    /**
     * @param  string  $secret  署名の秘密の値（.env の REMOTE_TICKET_SECRET。nginx の設定と同じ値）
     * @param  int  $hours  はじめての人の整理券が使える時間
     * @param  int  $knownDays  出席できたことがあるブラウザの整理券が使える日数（出席するたびに延びる）
     */
    public function __construct(
        private CookieJar $cookies,
        private ClockInterface $clock,
        private string $secret,
        private int $hours,
        private int $knownDays,
    ) {}

    /**
     * 送られてきた整理券（ない・期限切れ・書き換えられているなら null）
     *
     * @return array{id: string, known: bool, expires: int}|null id … 回数を数えるキー
     */
    public function read(Request $request): ?array
    {
        $value = $request->cookies->get(self::COOKIE);
        if (! is_string($value) || preg_match(self::PATTERN, $value, $parts) !== 1) {
            return null;
        }
        [, $body, $kind, $expires, $signature] = $parts;
        if (! hash_equals($this->sign($body), $signature) || (int) $expires <= $this->now()) {
            return null;
        }

        return ['id' => $body, 'known' => $kind === 'k', 'expires' => (int) $expires];
    }

    /**
     * 画面を開いたときに配る整理券（まだ十分に使える整理券を持っていれば null。枠を増やせないように、同じものを使い続けてもらう）
     *   期限の半分を過ぎていたら、同じ種類の新しい整理券にする（受付の途中で期限が切れないように）
     */
    public function forPage(Request $request): ?Cookie
    {
        $ticket = $this->read($request);
        $known = $ticket !== null && $ticket['known'];
        if ($ticket !== null && intdiv($this->lifetime($known), 2) < $ticket['expires'] - $this->now()) {
            return null;
        }

        return $this->issue($known);
    }

    // 新しい整理券（$known … 出席URLで出席できたブラウザ）
    public function issue(bool $known): Cookie
    {
        $expires = $this->now() + $this->lifetime($known);
        $body = ($known ? 'k' : 'n').".{$expires}.".bin2hex(random_bytes(16));

        // HTTPS だけで送るか（secure）は、セッションのクッキーの設定と同じ
        return $this->cookies->make(self::COOKIE, "{$body}.{$this->sign($body)}", intdiv($this->lifetime($known), 60), '/remote', sameSite: Cookie::SAMESITE_LAX);
    }

    private function sign(string $body): string
    {
        return rtrim(strtr(base64_encode(md5("{$body} {$this->secret}", true)), '+/', '-_'), '=');
    }

    private function lifetime(bool $known): int
    {
        return $known ? $this->knownDays * 86400 : $this->hours * 3600;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
