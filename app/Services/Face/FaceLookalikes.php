<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Jobs\RebuildFaceIndex;
use App\Services\ClassHours;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 顔が似ている生徒どうしの紐づけ（face_lookalikes。config/face.php の lookalike）
 *   登録した顔写真の平均ベクトルどうしの類似度が similarity 以上の2人を紐づける（両方向に1行ずつ）。
 *   受付では「いまの授業の受講者」に、そのそっくりさんを足した顔ぶれの中で照合する（withLookalikes()）。
 *   受講者でないそっくりさん（隣のクラスの双子など）がカメラの前に立ったときに、受講者のだれかとして記録しないため。
 *   similarity は、照合で本人と認めるしきい値（face.threshold）より低くする（似ていても紐づかない2人を作らないように）
 *
 * いつ作り直すか
 *   照合の索引の版（FaceIndexVersion）が上がったら、版が変わってから最初の refreshIfStale() で、
 *   平均ベクトルが変わった生徒（写真の追加・削除、有効・停止の変更）の分だけ計算し直す。
 *   どの生徒が変わったかは、前回計算したときの平均ベクトル（暗号化してキャッシュに置いた控え）と比べて見つける。
 *   控えがない（はじめて・キャッシュを消した）か、変わった生徒が多いときは、全員の組み合わせを計算し直す。
 *   refreshIfStale() を呼ぶのは、RebuildFaceIndex（版を上げたあと）・教室のカメラの授業の一覧の読み直し・
 *   先生の受付の画面と、php artisan faces:lookalikes（全員分。--if-stale なら必要なときだけ）
 *
 * 受付の通信のあと（教室のカメラの授業の一覧の読み直し・先生の受付の画面）からは、refreshAfterCheckin() を呼ぶ
 *   ・授業の時間帯（ClassHours。1限の受付開始〜retention.prune.run_after）は計算しない
 *     変わった生徒の分だけでも、全校の平均ベクトル（全員分の写真を読んで復号する）が要るので、PHP-FPM のワーカーが数秒ふさがる。
 *     登校の時間帯の受付と重ならないように、キューのジョブ（index.rebuild が queue のとき）か、
 *     faces:lookalikes --if-stale（10分ごと。routes/console.php）にまかせる
 *   ・授業の時間帯の外は、変わった生徒の分だけを計算する（refreshIfStale(allowFullRebuild: false)）
 *     全員分（2,000人で約30秒）が必要なときは、そこでは計算せず、ジョブかコマンドにまわす
 *   計算し終えるまでは、表に残っている前回の紐づけで照合する（受付の照合そのものは、受講者の写真を直接使うので止まらない）
 *   控えと「計算済みの版」は、全校の索引と同じキャッシュに置く。Web サーバーが2台以上なら、共有のキャッシュ（redis など）にする
 *
 * 計算の重さ（PHP で内積1回 約13マイクロ秒。1024次元）
 *   1人分の計算し直し：全校1,000人なら内積 1,000回（約0.02秒）
 *   全員分：1,000人なら約50万回（約7秒）、2,000人なら約200万回（約30秒）。ジョブかコマンドで動かす
 */
final readonly class FaceLookalikes
{
    private const TABLE = 'face_lookalikes';

    private const INSERT_CHUNK = 500;

    public function __construct(
        private FaceIndex $index,
        private FaceIndexVersion $version,
        private CacheRepository $cache,   // 控え（前回の平均ベクトル）と、計算済みの版を置く場所
        // 控えは生体データ用の鍵で暗号化してから置く（FaceDataEncrypter。平文の特徴量をディスクに置かない）
        //   使うのは encryptString()・decryptString() だけなので StringEncrypter で受け取る（FaceIndex と同じ）
        private StringEncrypter $encrypter,
        private ClassHours $classHours,   // 授業の時間帯（受付の通信のあとからは、この間は計算しない。refreshAfterCheckin()）
        private string $modelVersion,
        private float $similarity,        // これ以上似ている2人を紐づける
        private float $fullRebuildRatio = 0.3, // 変わった生徒がこの割合を超えたら、全員分を計算し直す
        private int $lockSeconds = 600,   // 作り直しにかかる時間の上限（これを過ぎるとロックが外れる）
        private string $rebuild = 'after_response', // config/face.php の index.rebuild（全員分をキューのジョブにまわせるか）
    ) {}

    /**
     * 生徒たちと、そのそっくりさん（重複なし・小さい順）
     *
     * @param  list<int>  $studentIds
     * @return list<int>
     */
    public function withLookalikes(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $ids = $studentIds;
        foreach (array_chunk(array_values(array_unique($studentIds)), 1000) as $chunk) {
            foreach (DB::table(self::TABLE)->whereIn('student_id', $chunk)->pluck('lookalike_id') as $id) {
                $ids[] = (int) $id;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * 受付の通信のあと（教室のカメラの授業の一覧の読み直し・先生の受付の画面の返事のあと）から呼ぶ
     *   授業の時間帯は計算しない（版が変わっていれば、index.rebuild が queue ならジョブを入れ、そうでなければ
     *   faces:lookalikes --if-stale か、授業の時間帯が終わってからの呼び出しにまかせる）
     *   授業の時間帯の外は、変わった生徒の分だけを計算する（全員分は計算しない）
     *
     * @param  DateTimeInterface  $now  いまの時刻（呼ぶ側の時計 CheckinTime から取ったもの）
     * @return bool 計算し直したら true
     */
    public function refreshAfterCheckin(DateTimeInterface $now): bool
    {
        // ふだんは、数秒だけ置いておいた版で比べる（授業の一覧の読み直しのたびに DB に聞かない）
        if ($this->builtVersion() === $this->version->current()) {
            return false;
        }

        if ($this->classHours->contains($now)) {
            if ($this->rebuild === 'queue') {
                RebuildFaceIndex::dispatch(); // キューのワーカーが計算する（ShouldBeUnique なので、何回呼んでも1つだけ）
            }

            return false;
        }

        return $this->refreshIfStale(allowFullRebuild: false);
    }

    /**
     * 照合の索引の版が、前回計算したときから変わっていれば、変わった生徒の分を計算し直す
     * ほかのリクエストが計算しているときは、何もしない（次の機会にまわす）
     *
     * @param  bool  $allowFullRebuild  全員分の計算までしてよいか。受付の通信のあとからは false にする
     *                                  （false で全員分が必要なときは、requestFullRebuild() にまわして、ここでは計算しない）
     * @param  int|null  $lockSeconds  作り直しのロックを残す秒数の上限（省くと、このクラスの設定。時間の上限があるジョブは、その秒数を渡す）
     * @return bool 計算し直したら true
     */
    public function refreshIfStale(bool $allowFullRebuild = true, ?int $lockSeconds = null): bool
    {
        // ふだんは、数秒だけ置いておいた版で比べる（授業の一覧の読み直しのたびに DB に聞かない）
        if ($this->builtVersion() === $this->version->current()) {
            return false;
        }

        return $this->withLock(function () use ($allowFullRebuild): bool {
            $current = $this->version->current(fresh: true);
            if ($this->builtVersion() === $current) {
                return false; // ほかのリクエストが、先に計算した
            }

            $centroids = $this->index->currentCentroids();
            $previous = $this->snapshot();
            $changed = $previous === null ? null : $this->changedIds($previous, $centroids);
            $needsFull = $changed === null || count($changed) > max(50, (int) (count($centroids) * $this->fullRebuildRatio));

            if ($needsFull && ! $allowFullRebuild) {
                $this->requestFullRebuild($current);

                return false; // 計算済みの版は進めない（全員分を計算するまで、ここでは毎回確かめるだけ）
            }

            if ($needsFull) {
                $this->rebuildFrom($centroids);
            } elseif ($changed !== []) {
                $this->refreshFor($changed, $centroids);
            }

            $this->remember($current, $centroids);

            return true;
        }, $lockSeconds) ?? false;
    }

    /**
     * 全員分の計算を、受付の通信の外にまわす
     *   index.rebuild が queue … RebuildFaceIndex をキューに入れる（ShouldBeUnique なので、何回呼んでも1つだけ）
     *   それ以外 … faces:lookalikes --if-stale（routes/console.php の10分ごと）か、次に写真を変えたときの RebuildFaceIndex にまかせる。
     *             cron もキューもない環境で気づけるように、版ごとに1回だけログに残す
     */
    private function requestFullRebuild(int $version): void
    {
        if ($this->rebuild === 'queue') {
            RebuildFaceIndex::dispatch();

            return;
        }

        if ($this->cache->add("face_lookalikes:{$this->modelVersion}:full_rebuild_pending:v{$version}", true, now()->addDay())) {
            Log::warning('顔が似ている生徒どうしの紐づけを、全員分計算し直す必要があります。php artisan faces:lookalikes を実行してください（cron があれば10分以内に自動で計算されます）。', [
                'face_index_version' => $version,
            ]);
        }
    }

    /**
     * 全員の組み合わせを計算し直す（php artisan faces:lookalikes）
     *
     * @return int 紐づけた組の数
     */
    public function rebuildAll(): int
    {
        return $this->withLock(function (): int {
            $current = $this->version->current(fresh: true);
            $centroids = $this->index->currentCentroids();
            $pairs = $this->rebuildFrom($centroids);
            $this->remember($current, $centroids);

            return $pairs;
        }) ?? 0;
    }

    /**
     * 全員の組み合わせを計算して、表を入れ替える
     *
     * @param  array<int, string>  $centroids
     * @return int 紐づけた組の数
     */
    private function rebuildFrom(array $centroids): int
    {
        // 全員分は時間がかかる（1,000人で数秒、2,000人で30秒ほど）。PHP の実行時間の上限で止まらないように延ばす
        if (function_exists('set_time_limit')) {
            set_time_limit($this->lockSeconds);
        }

        $vectors = $this->unpackAll($centroids);
        $ids = array_keys($vectors);
        $rows = [];
        $count = count($ids);
        for ($i = 0; $i < $count; $i++) {
            $a = $vectors[$ids[$i]];
            for ($j = $i + 1; $j < $count; $j++) {
                $score = FaceVector::dot($a, $vectors[$ids[$j]]);
                if ($score >= $this->similarity) {
                    array_push($rows, ...$this->pairRows($ids[$i], $ids[$j], $score));
                }
            }
        }

        DB::transaction(function () use ($rows): void {
            DB::table(self::TABLE)->delete();
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                DB::table(self::TABLE)->insert($chunk);
            }
        });

        return intdiv(count($rows), 2);
    }

    /**
     * 変わった生徒の分だけ計算し直す（その生徒が入っている組を消して、いまの平均ベクトルで組み直す）
     *
     * @param  list<int>  $changed
     * @param  array<int, string>  $centroids
     */
    private function refreshFor(array $changed, array $centroids): void
    {
        $vectors = $this->unpackAll($centroids);
        $changedSet = array_fill_keys($changed, true);
        $rows = [];
        foreach ($changed as $id) {
            if (! isset($vectors[$id])) {
                continue; // 写真がなくなった・停止した生徒は、組を消すだけ
            }
            foreach ($vectors as $otherId => $vector) {
                // 変わった生徒どうしは、片方からだけ計算する（同じ組を2回入れない）
                if ($otherId === $id || (isset($changedSet[$otherId]) && $otherId < $id)) {
                    continue;
                }
                $score = FaceVector::dot($vectors[$id], $vector);
                if ($score >= $this->similarity) {
                    array_push($rows, ...$this->pairRows($id, $otherId, $score));
                }
            }
        }

        DB::transaction(function () use ($changed, $rows): void {
            foreach (array_chunk($changed, 1000) as $chunk) {
                DB::table(self::TABLE)->whereIn('student_id', $chunk)->orWhereIn('lookalike_id', $chunk)->delete();
            }
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                DB::table(self::TABLE)->insert($chunk);
            }
        });
    }

    /**
     * 前回の控えと比べて、平均ベクトルが変わった・増えた・いなくなった生徒
     *
     * @param  array<int, string>  $previous
     * @param  array<int, string>  $current
     * @return list<int>
     */
    private function changedIds(array $previous, array $current): array
    {
        $changed = [];
        foreach ($current as $id => $packed) {
            if (($previous[$id] ?? null) !== $packed) {
                $changed[] = $id;
            }
        }
        foreach (array_keys(array_diff_key($previous, $current)) as $id) {
            $changed[] = $id;
        }

        return $changed;
    }

    /**
     * @param  array<int, string>  $centroids
     * @return array<int, list<float>>
     */
    private function unpackAll(array $centroids): array
    {
        $vectors = [];
        foreach ($centroids as $id => $packed) {
            $vector = unpack('g*', $packed);
            if ($vector !== false) {
                $vectors[$id] = array_values($vector);
            }
        }

        return $vectors;
    }

    /** @return list<array{student_id: int, lookalike_id: int, similarity: float}> 両方向の2行 */
    private function pairRows(int $a, int $b, float $score): array
    {
        $similarity = round($score, 4);

        return [
            ['student_id' => $a, 'lookalike_id' => $b, 'similarity' => $similarity],
            ['student_id' => $b, 'lookalike_id' => $a, 'similarity' => $similarity],
        ];
    }

    private function builtVersion(): ?int
    {
        $value = $this->cache->get($this->versionKey());

        return is_int($value) ? $value : null;
    }

    /** @param array<int, string> $centroids */
    private function remember(int $version, array $centroids): void
    {
        $this->cache->forever($this->snapshotKey(), $this->encrypter->encryptString(serialize($centroids)));
        $this->cache->forever($this->versionKey(), $version);
    }

    /** @return array<int, string>|null 前回計算したときの平均ベクトル（ない・読めないときは null） */
    private function snapshot(): ?array
    {
        $payload = $this->cache->get($this->snapshotKey());
        if (! is_string($payload)) {
            return null;
        }
        try {
            $value = unserialize($this->encrypter->decryptString($payload), ['allowed_classes' => false]);
        } catch (DecryptException) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null ロックを取れなかったら null
     */
    private function withLock(callable $callback, ?int $lockSeconds = null): mixed
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $callback();
        }

        $lock = $store->lock("face_lookalikes:{$this->modelVersion}:build", $lockSeconds ?? $this->lockSeconds);
        if (! $lock->get()) {
            return null;
        }
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function snapshotKey(): string
    {
        return "face_lookalikes:{$this->modelVersion}:snapshot";
    }

    private function versionKey(): string
    {
        return "face_lookalikes:{$this->modelVersion}:version";
    }
}
