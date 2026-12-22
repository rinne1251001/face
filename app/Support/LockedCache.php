<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * ロック付きの remember（config/school.php の cache）
 *   キャッシュが切れたとき・キーが変わったとき（時間割の版が上がったとき）に、
 *   同じキーを同時に作り直すのは1つのリクエストだけにする。ほかのリクエストは、でき上がりを待って読む。
 *   待っても終わらなければ、受付を止めないように自分で作る（作った値は同じなので、上書きしてよい）
 */
final readonly class LockedCache
{
    public function __construct(
        private CacheRepository $cache,
        private int $lockSeconds,
        private int $waitSeconds,
    ) {}

    /**
     * @template T
     *
     * @param  callable(): T  $build
     * @return T
     */
    public function remember(string $key, int $ttlSeconds, callable $build): mixed
    {
        $value = $this->cache->get($key);
        if ($value !== null) {
            return $value;
        }

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->put($key, $ttlSeconds, $build);
        }

        try {
            return $store->lock("{$key}:build", $this->lockSeconds)->block(
                $this->waitSeconds,
                fn (): mixed => $this->cache->get($key) ?? $this->put($key, $ttlSeconds, $build),
            );
        } catch (LockTimeoutException) {
            return $this->put($key, $ttlSeconds, $build);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $build
     * @return T
     */
    private function put(string $key, int $ttlSeconds, callable $build): mixed
    {
        $value = $build();
        $this->cache->put($key, $value, $ttlSeconds);

        return $value;
    }
}
