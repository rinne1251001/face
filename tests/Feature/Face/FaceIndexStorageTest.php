<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Services\Face\FaceIndex;
use App\Services\Face\FaceIndexVersion;
use App\Services\Face\FaceMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsSchool;
use Tests\Support\FakeFaces;
use Tests\TestCase;

/**
 * 全校の平均ベクトルの置き場所（FaceIndex）
 *   キーは1つだけで、中身に版番号を入れて上書きする（版ごとのファイルが残り続けない。消した生徒の特徴量も、作り直すと消える）
 */
class FaceIndexStorageTest extends TestCase
{
    use BuildsSchool;
    use FakeFaces;
    use RefreshDatabase;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        config(['face.index.rebuild' => 'lazy']);
        $this->setUpSchool();
        $this->key = 'face_centroids_enc:'.config()->string('face.model_version');
    }

    public function test_index_is_overwritten_in_place_and_forgets_removed_students(): void
    {
        [$a, $b] = [$this->studentOf(), $this->studentOf()];
        $this->registerFace($a);
        $this->registerFace($b);
        $this->assertSame([$a->id, $b->id], array_keys($this->index()->currentCentroids()));
        $files = $this->cacheFiles();
        $first = Cache::store('file')->get($this->key);

        for ($i = 0; $i < 3; $i++) {
            app(FaceIndexVersion::class)->bump();
            $this->index()->warm();
        }
        $b->faceSamples()->sole()->delete();
        $this->assertSame([$a->id], array_keys($this->index()->currentCentroids()));

        $this->assertSame($files, $this->cacheFiles()); // ファイルは増えない
        $stored = Cache::store('file')->get($this->key);
        $this->assertSame(app(FaceIndexVersion::class)->current(fresh: true), $stored['version']);
        $this->assertGreaterThan($first['version'], $stored['version']);
    }

    // 数秒だけ置いてある前の版のまま動いているプロセスが、新しい索引を古い版で上書きしない
    public function test_process_with_an_older_cached_version_does_not_overwrite_the_index(): void
    {
        $student = $this->studentOf();
        $this->registerFace($student);
        $old = app(FaceIndexVersion::class)->current(fresh: true);
        app(FaceIndexVersion::class)->bump();
        $this->index()->warm();
        $stored = Cache::store('file')->get($this->key);

        $this->app->make(FaceMemory::class)->flush();
        $this->app->make(FaceMemory::class)->putVersion($old, microtime(true), 5);
        $match = app(FaceIndex::class)->identify($this->capture($student));

        $this->assertSame($student->id, $match->bestStudentId);
        $this->assertSame($stored, Cache::store('file')->get($this->key));
    }

    // メモリに置いた値を使わずに、キャッシュから読む・作り直すところを確かめる
    private function index(): FaceIndex
    {
        $this->app->make(FaceMemory::class)->flush();

        return app(FaceIndex::class);
    }

    /** @return list<string> */
    private function cacheFiles(): array
    {
        $files = array_map(strval(...), $this->app->make('files')->allFiles(config()->string('cache.stores.file.path')));
        sort($files);

        return $files;
    }
}
