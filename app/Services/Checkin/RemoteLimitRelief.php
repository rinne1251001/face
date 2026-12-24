<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Psr\Clock\ClockInterface;

/**
 * 出席URLの回数制限を、しばらくの間だけ緩める（管理者の画面。Admin\RemoteLinkController）
 *   教室では、生徒みんなが学校の同じ接続元（IP）から送るので、だれか1人がわざと送り続けると、
 *   「出席URL＋接続元」ごとの枠（rate_limits の remote_*_link）を使い切って、ほかの生徒も受け付けられなくなる（429）
 *   一度出席できたブラウザは、この枠では数えないので止まらない（KnownStudentBrowser）。緩めるのは、はじめてのブラウザの生徒が受け付けられないとき
 *   緩めている間は、
 *     ・それまでに数えた回数を使わない（回数のキーに、緩めるたびに変わる値を入れる。AppServiceProvider::remoteLinkLimit()）
 *     ・「出席URL＋接続元」ごとの上限を、multiplier 倍にする（なくしはしない。キーワードを試し続けられないように）
 *     ・学籍番号ごと・ブラウザごとの枠は、そのまま
 *   minutes 分たつと、自動でもとに戻る（戻し忘れないように）
 *   置き場所は、回数制限と同じキャッシュ（config/cache.php の limiter）。Web サーバーが2台以上でも、共有のものなら全部に効く
 */
final readonly class RemoteLimitRelief
{
    public function __construct(
        private CacheRepository $cache,
        private ClockInterface $clock,
        private int $minutes,
        private int $multiplier,
    ) {}

    /** @return CarbonImmutable いつまで緩めるか */
    public function start(string $token): CarbonImmutable
    {
        $until = CarbonImmutable::instance($this->clock->now())->addMinutes($this->minutes);
        $this->cache->put(self::key($token), ['id' => bin2hex(random_bytes(8)), 'until' => $until->getTimestamp()], $this->minutes * 60);

        return $until;
    }

    public function stop(string $token): void
    {
        $this->cache->forget(self::key($token));
    }

    // 緩めている間なら、回数のキーに入れる値（緩めるたびに変わる。緩めていなければ null）
    public function activeId(string $token): ?string
    {
        return $this->find($token)['id'] ?? null;
    }

    // いつまで緩めているか（緩めていなければ null）
    public function until(string $token): ?CarbonImmutable
    {
        $found = $this->find($token);

        return $found === null ? null : CarbonImmutable::createFromTimestamp($found['until'], $this->clock->now()->getTimezone());
    }

    public function minutes(): int
    {
        return $this->minutes;
    }

    public function multiplier(): int
    {
        return $this->multiplier;
    }

    /** @return array{id: string, until: int}|null */
    private function find(string $token): ?array
    {
        $value = $this->cache->get(self::key($token));
        if (! is_array($value) || ! is_string($value['id'] ?? null) || ! is_int($value['until'] ?? null)) {
            return null;
        }

        return $value['until'] > $this->clock->now()->getTimestamp() ? ['id' => $value['id'], 'until' => $value['until']] : null;
    }

    // 出席URLの乱数は、キャッシュにそのまま置かない（ハッシュにする）
    private static function key(string $token): string
    {
        return 'remote-limit-relief:'.hash('sha256', $token);
    }
}
