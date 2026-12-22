<?php

declare(strict_types=1);

namespace Tests\Feature\Config;

use App\Support\TrustedProxyList;
use Tests\TestCase;

/**
 * 信頼するプロキシ（config/trustedproxy.php。Laravel の TrustProxies が読む）
 *   .env の TRUSTED_PROXIES（カンマ区切り）から TrustedProxyList::parse() で作る。空白と空の項目は除き、* と ** は外す
 *   読み方は parse() に値を渡して確かめる（手元の .env に TRUSTED_PROXIES があってもなくても、同じ結果になるように）
 */
class TrustedProxyConfigTest extends TestCase
{
    public function test_wildcards_and_blank_items_are_dropped(): void
    {
        $this->assertSame(['10.0.0.10', '10.0.1.0/24'], TrustedProxyList::parse(' 10.0.0.10 , *, 10.0.1.0/24,,**'));
    }

    public function test_no_proxies_are_trusted_when_empty_or_not_set(): void
    {
        $this->assertSame([], TrustedProxyList::parse(''));
        $this->assertSame([], TrustedProxyList::parse(null));
        $this->assertSame([], TrustedProxyList::parse('*'));
    }

    // 設定ファイルが、TRUSTED_PROXIES を parse() に通しているか（.env の値が何であっても成り立つ）
    public function test_config_file_reads_trusted_proxies_through_the_parser(): void
    {
        $this->assertSame(['proxies' => TrustedProxyList::parse(env('TRUSTED_PROXIES'))], require config_path('trustedproxy.php'));
    }
}
