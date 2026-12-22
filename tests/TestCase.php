<?php

namespace Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // テストが、手元の画面で使っているファイル（照合の索引のキャッシュ・顔写真）を読んだり、書き換えたりしないように、置き場所を分ける
    //   （照合の索引は、データベースの設定にかかわらず file キャッシュに置く。古い記録を消すテストは、期限切れのキャッシュと、行がない顔写真も消す）
    protected function setUp(): void
    {
        parent::setUp();

        $cache = storage_path('framework/testing/cache');
        (new Filesystem)->deleteDirectory($cache);
        config([
            'cache.stores.file.path' => $cache,
            'cache.stores.file.lock_path' => $cache,
            'filesystems.disks.local.root' => storage_path('framework/testing/local'),
        ]);
    }
}
