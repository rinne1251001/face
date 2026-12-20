<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * セキュリティのためのレスポンスヘッダーを付ける（config/security.php）
 *   すべての返事に付けるため、web グループではなく全体のミドルウェアに入れる（bootstrap/app.php）
 *   （ルートがない URL の 404 や、/up にも付く）
 *   コントローラーがもう付けているヘッダーは、上書きしない
 *
 *   Content-Security-Policy（いつも止める基本の部分）
 *     frame-ancestors 'none' … ほかのサイトの iframe に埋め込ませない（クリックジャッキングを防ぐ）
 *     base-uri 'self'・form-action 'self'・object-src 'none' … <base> のすり替え・ほかのサイトへのフォーム送信・プラグインを防ぐ
 *   Content-Security-Policy(-Report-Only)（読み込み先の細かい決まり。config の csp.mode）
 *     スクリプト・CSS は、自分のサイトのファイルと、nonce を付けたインラインの <script>・<style> だけ
 *     nonce は、このリクエストだけの値（Vite::useCspNonce()）。画面では nonce="{{ Vite::cspNonce() }}" と書く
 *
 *     @vite のタグには、Laravel が自動で付ける
 *   X-Frame-Options: DENY … frame-ancestors を知らない古いブラウザ向け
 *   Permissions-Policy … カメラ（顔認証）と USB（入校証リーダーの WebUSB）は、このサイト自身のページだけ。マイク・位置情報などは使わない
 *   X-Content-Type-Options: nosniff … ファイルの種類を、ブラウザに推測させない
 *   Referrer-Policy: same-origin … ほかのサイトへ移るとき、URL（生徒の ID などが入る）を送らない
 *   Strict-Transport-Security … https で開いたときだけ（config の hsts）
 */
final class SecurityHeaders
{
    public const MODE_REPORT_ONLY = 'report-only';

    public const MODE_ENFORCE = 'enforce';

    // いつも止める基本の部分
    private const BASE_POLICY = [
        'frame-ancestors' => ["'none'"],
        'base-uri' => ["'self'"],
        'form-action' => ["'self'"],
        'object-src' => ["'none'"],
    ];

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        // 画面を作る前に、このリクエストの nonce を決める（@vite のタグと、インラインの <script>・<style> に付ける）
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $mode = config()->string('security.csp.mode', self::MODE_REPORT_ONLY);
        $full = $this->fullPolicy($nonce);

        $this->set($response, 'Content-Security-Policy', self::render(
            $mode === self::MODE_ENFORCE ? $full : self::BASE_POLICY,
        ));
        if ($mode === self::MODE_REPORT_ONLY) {
            $this->set($response, 'Content-Security-Policy-Report-Only', self::render($full));
        }

        $this->set($response, 'X-Frame-Options', 'DENY');
        $this->set($response, 'Permissions-Policy', 'camera=(self), usb=(self), microphone=(), geolocation=(), payment=(), display-capture=()');
        $this->set($response, 'X-Content-Type-Options', 'nosniff');
        $this->set($response, 'Referrer-Policy', 'same-origin');

        $maxAge = config()->integer('security.hsts.max_age', 300);
        if ($request->isSecure() && $maxAge > 0) {
            $this->set($response, 'Strict-Transport-Security', "max-age={$maxAge}"
                .(config()->boolean('security.hsts.include_subdomains', false) ? '; includeSubDomains' : ''));
        }

        return $response;
    }

    /**
     * 読み込み先の細かい決まり（基本の部分も含む）
     *
     * @return array<string, list<string>>
     */
    private function fullPolicy(string $nonce): array
    {
        $hot = self::viteDevServer(); // npm run dev のときの Vite の開発サーバー（[http の元, ws の元]）

        $policy = [
            'default-src' => ["'self'"],
            // 'wasm-unsafe-eval' … 顔認識（Human）の WebAssembly を動かすため（eval は許さない）
            // cdn.jsdelivr.net … WebGL が使えないパソコンで、Human が WebAssembly の本体を読みに行く先（wasmPath を決めていないとき）
            'script-src' => ["'self'", "'nonce-{$nonce}'", "'wasm-unsafe-eval'", 'https://cdn.jsdelivr.net', ...$hot],
            // fonts.googleapis.com … 検索・入れ替えのアイコン（Material Symbols）
            'style-src' => ["'self'", "'nonce-{$nonce}'", 'https://fonts.googleapis.com', ...$hot],
            // style="…" の属性（画面の中の小さな調整・JavaScript が付ける位置や大きさ）は許す
            'style-src-attr' => ["'unsafe-inline'"],
            'font-src' => ["'self'", 'data:', 'https://fonts.gstatic.com', ...$hot],
            // data:・blob: … 撮った顔写真のプレビュー（canvas から作る画像）
            'img-src' => ["'self'", 'data:', 'blob:', ...$hot],
            // カメラの映像
            'media-src' => ["'self'", 'blob:', 'mediastream:'],
            // AI モデル（/models/human/）・受付の送信は自分のサイト。WebAssembly の本体は jsdelivr
            'connect-src' => ["'self'", 'https://cdn.jsdelivr.net', ...$hot],
            'worker-src' => ["'self'", 'blob:'],
            'manifest-src' => ["'self'"],
        ] + self::BASE_POLICY;

        if (config()->boolean('security.csp.report', true)) {
            $policy['report-uri'] = [route('csp.report', absolute: false)]; // 同じサイトの /csp-report（APP_URL に左右されないように、相対の URL）
        }

        return $policy;
    }

    /** @param  array<string, list<string>>  $policy */
    private static function render(array $policy): string
    {
        $parts = [];
        foreach ($policy as $directive => $sources) {
            $parts[] = $directive.' '.implode(' ', array_unique($sources));
        }

        return implode('; ', $parts);
    }

    private function set(Response $response, string $name, string $value): void
    {
        if (! $response->headers->has($name)) {
            $response->headers->set($name, $value);
        }
    }

    /**
     * npm run dev で Vite の開発サーバーが動いているときの、読み込み元（public/hot に書かれた URL）
     *   開発サーバーからスクリプト・CSS を読み、ws:// で画面の自動更新を受け取るため。本番（npm run build）では空
     *
     * @return list<string>
     */
    private static function viteDevServer(): array
    {
        if (! Vite::isRunningHot()) {
            return [];
        }
        $url = trim((string) @file_get_contents(public_path('hot')));
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $ws = $parts['scheme'] === 'https' ? 'wss' : 'ws';

        return ["{$parts['scheme']}://{$host}", "{$ws}://{$host}"];
    }
}
