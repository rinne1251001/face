<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 信頼するプロキシの一覧を、.env の TRUSTED_PROXIES（カンマ区切り）から作る（config/trustedproxy.php が使う）
 *   空白と空の項目は除く。* と ** は外す（だれでも X-Forwarded-For を付けて、接続元を偽れるようになるため）
 *   文字でない値（書かれていない・null）なら、どれも信じない（空の一覧）
 */
final class TrustedProxyList
{
    private const WILDCARDS = ['*', '**'];

    /** @return list<string> IP アドレス・CIDR の一覧 */
    public static function parse(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        $proxies = array_map(trim(...), explode(',', $value));

        return array_values(array_filter(
            $proxies,
            static fn (string $proxy): bool => $proxy !== '' && ! in_array($proxy, self::WILDCARDS, true),
        ));
    }
}
