<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Face\FaceIndex;
use App\Services\Face\FaceLookalikes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;

/**
 * 照合の索引（生徒ごとの平均ベクトル）と、顔が似ている生徒どうしの紐づけ（写真が変わった生徒の分だけ）を、先に作り直しておく
 *   FaceIndexVersion::bump() が、版を上げた保存のコミットのあとで投げる（DB に入る前の写真で作らないように）
 *   写真をまとめて登録すると何回も版が上がるので、キューに1つだけ置く（ShouldBeUniqueUntilProcessing）。
 *   作り直している間にまた版が上がったら、もう1つ入る
 *   時間の上限（$timeout）は、キューの retry_after（config/queue.php。90秒）より短くする
 *     長いと、まだ計算している間に「止まった」とみなされて、同じジョブがもう1つ動き出す。両方が同時に計算して、どちらも遅くなる
 *     retry_after を変えるときは、$timeout より長くしておく（ワーカーの --timeout より、このジョブの $timeout が優先される）
 *     時間切れになったら、やり直さずに失敗にする（$failOnTimeout。もう一度しても、同じところで時間切れになるため）。
 *     そのときは、10分ごとの faces:lookalikes --if-stale（時間の上限がない。routes/console.php）が計算する
 *   索引を file キャッシュに置いているときは、このジョブを動かしたサーバーの分だけが作り直される。
 *   Web サーバーが2台以上なら、キャッシュを redis などの共有のものにする（AppServiceProvider）
 */
final class RebuildFaceIndex implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80; // 秒。config/queue.php の retry_after（90）より短くする

    public bool $failOnTimeout = true;

    public int $uniqueFor = 300; // ワーカーが止まっていても、5分たてば次を入れられる

    public function uniqueId(): string
    {
        return 'face-index:'.config()->string('face.model_version');
    }

    public function handle(FaceIndex $index, FaceLookalikes $lookalikes): void
    {
        $index->warm();
        // ワーカーで動くときは、作り直しのロックも $timeout 秒まで（時間切れで強制終了されると、ロックを外せずに残るため）
        $lookalikes->refreshIfStale(lockSeconds: $this->runsInWorker() ? $this->timeout : null);
    }

    // キューのワーカーで動いているか（返事のあとに、その場で動かしたときは、$timeout では止まらない）
    private function runsInWorker(): bool
    {
        return $this->job !== null && ! $this->job instanceof SyncJob;
    }
}
