<?php

declare(strict_types=1);

namespace App\Services\Retention;

use FilesystemIterator;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Psr\Clock\ClockInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * 期限が切れたキャッシュを消す（1日1回。RecordPruner）
 *   Laravel の file・database のキャッシュは、同じキーをもう一度読むまで、期限切れの値を消さない。
 *   もう使わないキー（前の時間割の版・終わったセッションの回数制限など）は読まれないので、放っておくと増え続ける
 *   ・file     … storage/framework/cache/data のファイル（先頭の 10 文字が、期限の UNIX 時刻）
 *   ・database … cache の表の行（回数制限。1日で、接続元とブラウザの数だけ増える）
 *   ・redis など、期限が来たら自分で消すものは、何もしない
 *   期限が切れてから GRACE_SECONDS 秒は残す（ちょうど書き直しているところの値を消さないように）
 *   file を使うサーバーが2台以上あるときは、このサーバーの分だけを消す
 */
final readonly class ExpiredCache
{
    private const GRACE_SECONDS = 3600;

    private const EXPIRATION_LENGTH = 10; // Illuminate\Cache\FileStore が、ファイルの先頭に書く期限の長さ

    private const CHECK_DEADLINE_EVERY = 200; // 何ファイルごとに、時間切れか調べるか

    /**
     * @param  list<string>  $stores  調べるキャッシュ（config/cache.php の stores の名前）
     * @param  int  $chunk  1回の DELETE で消す行数
     */
    public function __construct(
        private CacheManager $caches,
        private ClockInterface $clock,
        private array $stores,
        private int $chunk,
    ) {}

    /**
     * @param  float|null  $deadline  この時刻（microtime(true)）を過ぎたらやめる（null なら、すべて消し終えるまで）
     * @return bool すべて消し終えたか
     */
    public function prune(?float $deadline = null): bool
    {
        $limit = $this->clock->now()->getTimestamp() - self::GRACE_SECONDS;

        foreach (array_unique($this->stores) as $name) {
            $cache = $this->caches->store($name);
            $store = $cache instanceof Repository ? $cache->getStore() : null;
            $done = match (true) {
                $store instanceof FileStore => $this->pruneFiles($store->getDirectory(), $limit, $deadline),
                $store instanceof DatabaseStore => $this->pruneRows($store, config()->string("cache.stores.{$name}.table", 'cache'), $limit, $deadline),
                default => true,
            };
            if (! $done) {
                return false;
            }
        }

        return true;
    }

    // フォルダは消さない（同時に、同じフォルダへ書いているリクエストがエラーになるため）
    private function pruneFiles(string $directory, int $limit, ?float $deadline): bool
    {
        if (! is_dir($directory)) {
            return true;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD, // 調べている間に消えたフォルダ（cache:clear など）は飛ばす
        );
        $seen = 0;
        foreach ($files as $file) {
            if (++$seen % self::CHECK_DEADLINE_EVERY === 0 && self::expired($deadline)) {
                return false;
            }
            // キャッシュのファイル名は、キーの SHA-1（.gitignore などは消さない）
            if (! $file instanceof SplFileInfo || preg_match('/^[0-9a-f]{40}$/', $file->getFilename()) !== 1) {
                continue;
            }
            // 調べている間に、ほかのリクエストが消すこともあるので、読めない・消せないファイルは飛ばす
            $expiration = @file_get_contents($file->getPathname(), length: self::EXPIRATION_LENGTH);
            if (is_string($expiration) && ctype_digit($expiration) && (int) $expiration < $limit) {
                @unlink($file->getPathname());
            }
        }

        return true;
    }

    private function pruneRows(DatabaseStore $store, string $table, int $limit, ?float $deadline): bool
    {
        do {
            $count = $store->getConnection()->table($table)->where('expiration', '<', $limit)->limit($this->chunk)->delete();
            if ($count > 0 && self::expired($deadline)) {
                return false;
            }
        } while ($count > 0);

        return true;
    }

    private static function expired(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }
}
