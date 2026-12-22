<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * セキュリティのためのレスポンスヘッダー（App\Http\Middleware\SecurityHeaders。config/security.php）
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    // 画面には、埋め込みの禁止・カメラと USB の使用・CSP（記録だけ）が付く。インラインの <script> の nonce はヘッダーと同じ
    public function test_pages_have_security_headers_and_matching_nonce(): void
    {
        $response = $this->get('/teacher/login')->assertOk();

        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringContainsString('camera=(self)', (string) $response->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('usb=(self)', (string) $response->headers->get('Permissions-Policy'));

        // いつも止める基本の部分
        $enforced = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'none'", $enforced);
        $this->assertStringNotContainsString('script-src', $enforced);

        // 既定は report-only：読み込み先の決まりは、記録するだけ
        $reportOnly = (string) $response->headers->get('Content-Security-Policy-Report-Only');
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9]+)'/", $reportOnly);
        $this->assertStringContainsString('report-uri /csp-report', $reportOnly);

        preg_match("/'nonce-([A-Za-z0-9]+)'/", $reportOnly, $header);
        preg_match('/<script nonce="([^"]+)"/', (string) $response->getContent(), $html);
        $this->assertSame($header[1] ?? null, $html[1] ?? 'no inline script');
    }

    // ルートがない URL（404）にも付く（全体のミドルウェアのため）
    public function test_not_found_page_has_headers(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertHeader('X-Frame-Options', 'DENY');
    }

    // HSTS は https のときだけ
    public function test_hsts_only_over_https(): void
    {
        $this->get('http://localhost/teacher/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/teacher/login')->assertHeader('Strict-Transport-Security', 'max-age=300');

        config(['security.hsts.max_age' => 0]);
        $this->get('https://localhost/teacher/login')->assertHeaderMissing('Strict-Transport-Security');
    }

    // enforce にすると、読み込み先の決まりも止める。off なら基本の部分だけ
    public function test_csp_modes(): void
    {
        config(['security.csp.mode' => 'enforce']);
        $response = $this->get('/teacher/login');
        $this->assertStringContainsString("script-src 'self' 'nonce-", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');

        config(['security.csp.mode' => 'off']);
        $response = $this->get('/teacher/login');
        $this->assertStringNotContainsString('script-src', (string) $response->headers->get('Content-Security-Policy'));
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    // 違反の知らせは、どの画面で・どの決まりに・何が引っかかったかだけをログに残す。セッションは作らない
    public function test_csp_report_is_logged_without_session(): void
    {
        Log::shouldReceive('channel')->once()->with('csp')->andReturnSelf();
        Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['directive'] === 'script-src-elem'
            && $context['blocked'] === 'https://evil.example/x.js'
            && $context['page'] === 'https://localhost/teacher/login');

        $report = json_encode(['csp-report' => [
            'document-uri' => 'https://localhost/teacher/login',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://evil.example/x.js',
            'disposition' => 'report',
        ]], JSON_THROW_ON_ERROR);

        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $report)
            ->assertNoContent()
            ->assertCookieMissing((string) config('session.cookie'));
    }

    // 知らせは接続元ごとに1分30回まで（ログをあふれさせないように）
    public function test_csp_report_is_rate_limited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], '{}')->assertNoContent();
        }
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], '{}')->assertTooManyRequests();
    }

    // 外の CDN からは、スクリプトも WebAssembly も読み込まない（WebAssembly の本体は、自分のサイトに置いてある）
    public function test_policy_does_not_allow_public_cdn(): void
    {
        config(['security.csp.mode' => 'enforce']);
        $policy = (string) $this->withoutVite()->get('/admin/login')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("connect-src 'self'", $policy);
        $this->assertStringNotContainsString('jsdelivr', $policy);
        foreach (['tfjs-backend-wasm.wasm', 'tfjs-backend-wasm-simd.wasm', 'tfjs-backend-wasm-threaded-simd.wasm'] as $file) {
            $this->assertFileExists(public_path("models/tfjs-wasm/{$file}"));
        }
        $this->assertStringContainsString("WASM_PATH = '/models/tfjs-wasm/'", (string) file_get_contents(resource_path('js/face-engine.js')));
    }
}
