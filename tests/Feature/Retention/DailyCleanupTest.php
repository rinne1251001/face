<?php

declare(strict_types=1);

namespace Tests\Feature\Retention;

use App\Models\FaceSample;
use App\Services\Face\FaceImageStore;
use App\Services\Retention\OrphanFaceImages;
use App\Services\Retention\RecordPruner;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsSchool;
use Tests\Support\FakeFaces;
use Tests\TestCase;

/**
 * 1日1回の掃除（RecordPruner）のうち、保持期間の行ではないもの
 *   期限が切れたキャッシュ（ExpiredCache）・データベースに行がない顔写真のファイル（OrphanFaceImages）
 */
class DailyCleanupTest extends TestCase
{
    use BuildsSchool;
    use FakeFaces;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpSchool('17:00:00');
    }

    public function test_expired_cache_files_are_deleted(): void
    {
        $file = Cache::store('file');
        $file->put('short', 'x', 60);
        $file->put('long', 'x', 7 * 24 * 3600);
        $file->forever('forever', 'x');
        $directory = config()->string('cache.stores.file.path');
        file_put_contents($directory.'/.gitignore', '*');
        file_put_contents($directory.'/notes.txt', '1000000000');
        $this->assertCount(4, $this->app->make('files')->allFiles($directory)); // .gitignore は数えない

        $this->travel(1)->days();
        $this->assertTrue(app(RecordPruner::class)->run());

        $this->assertCount(3, $this->app->make('files')->allFiles($directory));
        $this->assertSame([null, 'x', 'x'], [$file->get('short'), $file->get('long'), $file->get('forever')]);
        $this->assertFileExists($directory.'/.gitignore');
    }

    public function test_expired_rate_limit_rows_are_deleted(): void
    {
        config(['cache.limiter' => 'database']);
        $limiter = new RateLimiter(Cache::store('database'));
        for ($i = 0; $i < 3; $i++) {
            $limiter->hit("remote-identify-session:{$i}", 60);
        }
        $this->travel(1)->days();
        $limiter->hit('now', 60);
        $this->assertSame(8, DB::table('cache')->count()); // 1つのキーにつき、回数と期限の2行

        $this->assertTrue(app(RecordPruner::class)->run());

        $this->assertSame(2, DB::table('cache')->count());
        $this->assertSame(1, $limiter->attempts('now'));
    }

    public function test_photo_files_without_a_row_are_deleted_after_a_day(): void
    {
        $student = $this->studentOf();
        $this->registerFace($student);
        $images = app(FaceImageStore::class);
        [$kept, $orphan, $recent] = [$images->put($student->id, 'jpeg'), $images->put($student->id, 'jpeg'), $images->put($student->id, 'jpeg')];
        FaceSample::query()->sole()->update(['image_path' => $kept]);
        Storage::disk('local')->put('faces/README.md', 'x');
        foreach ([$kept, $orphan, 'faces/README.md'] as $path) {
            touch(Storage::disk('local')->path($path), now()->subDays(2)->getTimestamp());
        }
        touch(Storage::disk('local')->path($recent), now()->subHours(1)->getTimestamp()); // いま登録しているところかもしれない

        $this->assertTrue(app(RecordPruner::class)->run());

        Storage::disk('local')->assertExists([$kept, $recent, 'faces/README.md']);
        Storage::disk('local')->assertMissing($orphan);
    }

    // 時間切れなら、途中でやめて「終わっていない」と返す。次に呼ばれたときに、残りを消し終える
    public function test_photo_cleanup_stops_at_the_deadline_and_continues_later(): void
    {
        $student = $this->studentOf();
        $this->registerFace($student);
        $images = app(FaceImageStore::class);
        FaceSample::query()->sole()->update(['image_path' => $images->put($student->id, 'jpeg')]);
        for ($i = 0; $i < 3; $i++) {
            touch(Storage::disk('local')->path($images->put($student->id, 'jpeg')), now()->subDays(2)->getTimestamp());
        }

        $this->assertFalse(app(OrphanFaceImages::class)->prune(microtime(true) - 1));
        $this->assertCount(4, $images->paths());

        $this->assertTrue(app(OrphanFaceImages::class)->prune(microtime(true) + 60));
        $this->assertCount(1, $images->paths());
    }

    // 写真の行が1つもないときは、消さない（つなぐデータベースを間違えたときに、写真を全部消してしまわないように）
    public function test_photos_are_kept_when_the_database_has_no_photo_rows(): void
    {
        $path = app(FaceImageStore::class)->put(1, 'jpeg');
        touch(Storage::disk('local')->path($path), now()->subDays(30)->getTimestamp());

        $this->assertTrue(app(RecordPruner::class)->run());

        Storage::disk('local')->assertExists($path);
    }
}
