<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Jobs\RebuildFaceIndex;
use Illuminate\Support\Facades\DB;

/**
 * 照合の索引の版（face_index_state の1行）。顔写真の追加・削除、生徒の有効/停止の変更で +1 する
 *   照合のたびに DB に聞かないように、読んだ版を cacheSeconds 秒だけ APCu とこのプロセスのメモリに置く（FaceMemory）
 *   （config/face.php の index.version_cache_seconds。0 なら置かない）
 *   版を上げたあと、ほかのプロセスが新しい版を使い始めるまで、最大 cacheSeconds 秒かかる。
 *   その間に使われるのは直前の版の索引・受講者の特徴量で、写真を消した・生徒を停止した直後の数秒だけ、前の写真で照合することがある
 *   索引を作り直す側（RebuildFaceIndex・FaceLookalikes）は current(fresh: true) で、DB の版をそのまま読む
 */
final readonly class FaceIndexVersion
{
    private const TABLE = 'face_index_state';

    /**
     * @param  string  $rebuild  版を上げたあと、索引をいつ作り直すか（config/face.php の index.rebuild。bump() を参照）
     */
    public function __construct(
        private FaceMemory $memory,
        private int $cacheSeconds = 5,
        private string $rebuild = 'after_response',
    ) {}

    public function current(bool $fresh = false): int
    {
        $now = microtime(true);
        if (! $fresh) {
            $cached = $this->memory->version($now, $this->cacheSeconds);
            if ($cached !== null) {
                return $cached;
            }
        }

        $version = (int) (DB::table(self::TABLE)->where('id', 1)->value('version') ?? 0);
        $this->memory->putVersion($version, $now, $this->cacheSeconds);

        return $version;
    }

    /**
     * 顔写真の追加・削除、生徒の有効/停止の変更と「同じトランザクション」で呼ぶ
     * そのあと、照合の索引とそっくりさんの紐づけを前もって作り直す（いつ作り直すかは config/face.php の index.rebuild）
     *   after_response … 返事を返したあと、同じプロセスで作り直す（キューのワーカーはいらない）
     *   queue          … コミットしたあとで、キューのジョブを投げる（取り消されたら投げない）
     *   lazy           … 何もしない（教室のカメラが授業の一覧を読み直すときや、先生が受付の画面を開いたときに、
     *                    そっくりさんの紐づけを作り直す（変わった生徒の分だけ）。全員分は faces:lookalikes --if-stale。
     *                    全校の索引は、照合テストの画面で使うときに作る）
     * どの方法でも、1回のリクエストで何回版が上がっても、作り直すのは1回だけ（RebuildFaceIndex は ShouldBeUnique）
     */
    public function bump(): void
    {
        $updated = DB::table(self::TABLE)->where('id', 1)->increment('version');

        if ($updated === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'version' => 1]);
        }

        // このプロセスは、次から DB の版を読む（ほかのプロセスは、最大 cacheSeconds 秒あとから）
        $this->memory->forgetVersion();

        match ($this->rebuild) {
            // 返事を返したあとなら、版を上げたトランザクションはもう終わっている
            //（取り消されていても、いまの版の索引を作るだけで、困ることはない）
            'after_response' => RebuildFaceIndex::dispatchAfterResponse(),
            'queue' => RebuildFaceIndex::dispatch()->afterCommit(),
            default => null,
        };
    }
}