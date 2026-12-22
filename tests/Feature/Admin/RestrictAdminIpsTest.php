<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 管理者の画面を開ける接続元（App\Http\Middleware\RestrictAdminIps。.env の ADMIN_ALLOWED_IPS）
 *   * … どこからでも／一覧 … 一覧の接続元だけ／空 … 本番ではだれも開けない（開発・テストでは絞らない）
 */
class RestrictAdminIpsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_asterisk_allows_any_address_even_in_production(): void
    {
        $this->inProduction();
        config(['school.admin_allowed_ips' => ['*']]);

        $this->openFrom('203.0.113.5')->assertOk();   // 家など、学外から
        $this->openFrom('192.168.1.20')->assertOk();
    }

    public function test_list_allows_only_listed_addresses(): void
    {
        $this->inProduction();
        config(['school.admin_allowed_ips' => ['10.0.0.0/8', '192.168.1.10']]);

        $this->openFrom('10.1.2.3')->assertOk();
        $this->openFrom('192.168.1.10')->assertOk();
        $this->openFrom('203.0.113.5')->assertForbidden();
    }

    // 本番で空のまま（書き忘れ）なら、だれも開けない。原因はログに残す
    public function test_empty_list_is_closed_in_production(): void
    {
        $this->inProduction();
        config(['school.admin_allowed_ips' => []]);
        Log::spy();

        $this->openFrom('192.168.1.20')->assertForbidden();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'ADMIN_ALLOWED_IPS'))->once();
    }

    // 開発・テストの環境で空なら、これまでどおり絞らない
    public function test_empty_list_is_open_outside_production(): void
    {
        config(['school.admin_allowed_ips' => []]);

        $this->openFrom('203.0.113.5')->assertOk();
    }

    private function inProduction(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
    }

    private function openFrom(string $ip): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('/admin/login');
    }
}
