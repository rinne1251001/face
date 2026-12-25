<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\RemoteLink;
use Illuminate\Cache\RateLimiter;

/**
 * 出席URLのキーワードの間違いを、出席URL＋接続元ごとに数える（config/school.php の remote_wrong_keywords）
 *   多すぎても、受付は止めない。学校の中では、みんなが同じ接続元なので、止めると、だれか1人が間違いを送り続けるだけで、
 *   キーワードを知っている生徒まで受け付けられなくなる
 *   代わりに、そのあいだに同じ接続元から、はじめてのブラウザで記録した出席に「要確認」を付ける（RemoteCheckinController）
 *     キーワードを総当たりで当てて出席にしても、先生の出席一覧でわかるように
 *     出席できたことがあるブラウザには付けない（整理券ごとの回数制限があるので、総当たりには使えない）
 */
final readonly class WrongKeywords
{
    public function __construct(
        private RateLimiter $limiter,
        private int $max,
        private int $decaySeconds,
    ) {}

    public function record(RemoteLink $link, ?string $ip): void
    {
        $this->limiter->hit(self::key($link, $ip), $this->decaySeconds);
    }

    public function tooMany(RemoteLink $link, ?string $ip): bool
    {
        return $this->limiter->tooManyAttempts(self::key($link, $ip), $this->max);
    }

    private static function key(RemoteLink $link, ?string $ip): string
    {
        return "remote-wrong-keywords:{$link->id}|{$ip}";
    }
}
