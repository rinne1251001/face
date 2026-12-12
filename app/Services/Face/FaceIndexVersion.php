<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Jobs\RebuildFaceIndex;
use Illuminate\Support\Facades\DB;

/**
 * 照合の索引の版（face_index_state の1行）。顔写真の追加・削除、生徒の有効/停止の変更で +1 する
 *   照合のたびに DB に聞かないように、読んだ版を cacheSeconds 秒だけ APCu とこのプロセスのメモリに置く
 *   （config/face.php の index.version_cache_seconds。0 なら置かない）
 *   版を上げたあと、ほかのプロセスが新しい版を使い始めるまで、最大 cacheSeconds 秒かかる。
 *   その間に使われるのは直前の版の索引・受講者の特徴量で、写真を消した・生徒を停止した直後の数秒だけ、前の写真で照合することがある
 *   索引を作り直す側（RebuildFaceIndex・FaceLookalikes）は current(fresh: true) で、DB の版をそのまま読む
 */
final class FaceIndexVersion
{
    private const TABLE = 'face_index_state';
    private const APCU_KEY = 'face_index_version';

    /** @var array{0: int, 1: float}|null このプロセスで最後に読んだ版と、読んだ時刻（秒） */
    private static ?array $memo = null;

    public function __construct(private readonly int $cacheSeconds = 5) {}

    public function current(bool $fresh = false): int
    {
        $now = microtime(true);
        if (! $fresh && $this->cacheSeconds > 0) {
            if (self::$memo !== null && $now - self::$memo[1] < $this->cacheSeconds) {
                return self::$memo[0];
            }
            if ($this->usesApcu()) {
                $success = false;
                $value = apcu_fetch(self::APCU_KEY, $success);
                if ($success && is_int($value)) {
                    self::$memo = [$value, $now];

                    return $value;
                }
            }
        }

        $version = (int) (DB::table(self::TABLE)->where('id', 1)->value('version') ?? 0);
        if ($this->cacheSeconds > 0) {
            self::$memo = [$version, $now];
            if ($this->usesApcu()) {
                apcu_store(self::APCU_KEY, $version, $this->cacheSeconds);
            }
        }

        return $version;
    }

    /**
     * 顔写真の追加・削除、生徒の有効/停止の変更と「同じトランザクション」で呼ぶ
     * そのあと、照合の索引とそっくりさんの紐づけを前もって作り直す（いつ作り直すかは config/face.php の index.rebuild）
     *   after_response … 返事を返したあと、同じプロセスで作り直す（キューのワーカーはいらない）
     *   queue          … コミットしたあとで、キューのジョブを投げる（取り消されたら投げない）
     *   lazy           … 何もしない（教室のカメラが授業の一覧を読み直すときや、先生が受付の画面を開いたときに、
     *                    そっくりさんの紐づけを作り直す。全校の索引は、照合テストの画面で使うときに作る）
     * どの方法でも、1回のリクエストで何回版が上がっても、作り直すのは1回だけ（RebuildFaceIndex は ShouldBeUnique）
     */
    public function bump(): void
    {
        $updated = DB::table(self::TABLE)->where('id', 1)->increment('version');

        if ($updated === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'version' => 1]);
        }

        // このプロセスは、次から DB の版を読む（ほかのプロセスは、最大 cacheSeconds 秒あとから）
        self::$memo = null;
        if ($this->usesApcu()) {
            apcu_delete(self::APCU_KEY);
        }

        match (config('face.index.rebuild', 'after_response')) {
            // 返事を返したあとなら、版を上げたトランザクションはもう終わっている
            //（取り消されていても、いまの版の索引を作るだけで、困ることはない）
            'after_response' => RebuildFaceIndex::dispatchAfterResponse(),
            'queue' => RebuildFaceIndex::dispatch()->afterCommit(),
            default => null,
        };
    }

    private function usesApcu(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }
}