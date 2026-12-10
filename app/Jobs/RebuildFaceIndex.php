<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Face\FaceIndex;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 照合の索引（生徒ごとの平均ベクトル）を、照合より先に作り直しておく
 *   FaceIndexVersion::bump() が、版を上げた保存のコミットのあとで投げる（DB に入る前の写真で作らないように）
 *   写真をまとめて登録すると何回も版が上がるので、キューに1つだけ置く（ShouldBeUniqueUntilProcessing）。
 *   作り直している間にまた版が上がったら、もう1つ入る
 *   索引を file キャッシュに置いているときは、このジョブを動かしたサーバーの分だけが作り直される。
 *   Web サーバーが2台以上なら、キャッシュを redis などの共有のものにする（AppServiceProvider）
 */
final class RebuildFaceIndex implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300; // ワーカーが止まっていても、5分たてば次を入れられる

    public function uniqueId(): string
    {
        return 'face-index:'.config()->string('face.model_version');
    }

    public function handle(FaceIndex $index): void
    {
        $index->warm();
    }
}