<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Jobs\RebuildFaceIndex;
use Illuminate\Support\Facades\DB;

final class FaceIndexVersion
{
    private const TABLE = 'face_index_state';

    public function current(): int
    {
        return (int) (DB::table(self::TABLE)->where('id', 1)->value('version') ?? 0);
    }

    /**
     * 顔写真の追加・削除、生徒の有効/停止の変更と「同じトランザクション」で呼ぶ
     * そのあと、照合の索引を前もって作り直す（いつ作り直すかは config/face.php の index.rebuild）
     *   after_response … 返事を返したあと、同じプロセスで作り直す（キューのワーカーはいらない）
     *   queue          … コミットしたあとで、キューのジョブを投げる（取り消されたら投げない）
     *   lazy           … 何もしない（次に全校で照合したリクエストが作る）
     * どの方法でも、1回のリクエストで何回版が上がっても、作り直すのは1回だけ（RebuildFaceIndex は ShouldBeUnique）
     */
    public function bump(): void
    {
        $updated = DB::table(self::TABLE)->where('id', 1)->increment('version');

        if ($updated === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'version' => 1]);
        }

        match (config('face.index.rebuild', 'after_response')) {
            // 返事を返したあとなら、版を上げたトランザクションはもう終わっている
            //（取り消されていても、いまの版の索引を作るだけで、困ることはない）
            'after_response' => RebuildFaceIndex::dispatchAfterResponse(),
            'queue' => RebuildFaceIndex::dispatch()->afterCommit(),
            default => null,
        };
    }
}