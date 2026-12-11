<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Models\FaceSample;
use App\Models\Student;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Builder;

/**
 * 顔の照合（config/face.php の threshold・margin・index）
 *   verify()            … 入校証の持ち主と照合する（持ち主と、比べる相手の写真だけを読む）
 *   identifyPreferring() … 入校証なし：先にいまの授業の受講者だけで照合し、だれとも決まらなければ全校で照合する
 *   identify()          … 入校証なし：全校の平均ベクトルで上位に絞ってから照合する
 *
 * 平均ベクトル（全校の索引）の置き場所
 *   1. このプロセスのメモリ（Octane・キューのワーカーのように、リクエストをまたいで動き続けるとき）
 *   2. APCu（PHP-FPM のワーカーどうしで共有。復号済みの値を置くので、ディスクには書かれない）
 *   3. キャッシュ（暗号化してから置く。storage/framework/cache に平文の特徴量を残さない）
 *   どれもキーに版番号（FaceIndexVersion）が入るので、写真や生徒の有効・停止が変わると、古い索引は使われない。
 *   版が上がったら、RebuildFaceIndex（キューのジョブ）が先に作り直しておく。
 *
 * 受講者の顔写真の特徴量（verify()・identifyWithin() で使う）も、復号したものを同じ場所（1 か 2）に置く
 *   キーは「版番号＋受講者の顔ぶれ」。受付のたびに、同じ授業の受講者の写真を何百枚も DB から読んで復号しない。
 *   写真の追加・削除や、生徒の有効・停止が変わると版が上がるので、古い写真や停止した生徒は使われない。
 *   受講者の入れ替えは顔ぶれが変わるので、別のキーになる。
 */
final class FaceIndex
{
    /** @var array<string, array<int, string>> このプロセスのメモリに置いた平均ベクトル（いちばん新しい版の1つだけ） */
    private static array $local = [];

    /** @var array<string, array<int, list<string>>> このプロセスのメモリに置いた受講者の特徴量（新しいものから ROSTER_SLOTS 組まで） */
    private static array $localRosters = [];

    private const ROSTER_SLOTS = 8;

    public function __construct(
        private readonly CacheRepository $cache, // 索引の置き場所（キーに版番号が入るので、サーバーごとでもよい）
        private readonly Encrypter $encrypter,   // 平均ベクトルは、暗号化してからキャッシュに置く（DB の特徴量と同じく、平文でディスクに置かない）
        private readonly FaceIndexVersion $version,
        private readonly string $modelVersion,
        private readonly float $threshold,
        private readonly float $margin,
        private readonly int $identifyCandidates = 5, // 平均ベクトルで絞り込む人数
        private readonly int $displayCandidates = 3,  // identify() が返す候補の数（照合テストの画面に出す）
        private readonly int $buildLockSeconds = 60,  // 作り直しにかかる時間の上限（これを過ぎるとロックが外れる）
        private readonly int $buildWaitSeconds = 15,  // 最初の1回だけ、でき上がりを待つ時間
        private readonly string $memory = 'auto',     // auto / apcu / process / none（config/face.php の index.memory）
        private readonly int $memoryTtlSeconds = 3600,
        private readonly int $rosterMemoryTtlSeconds = 1800, // 受講者の特徴量を APCu に置く秒数
        private readonly int $rosterMemoryMaxSamples = 2000, // これより写真の多い顔ぶれは、メモリに置かない
    ) {}

    /**
     * 入校証の持ち主と照合する（全校の索引は読まない）。
     * 比べる相手は「この教室で受付中の授業の受講者」に限り、他人のほうが近ければ不一致にする。
     *
     * @param list<float> $unitQuery 正規化済みの特徴量
     * @param list<int> $rivalIds
     */
    public function verify(Student $owner, array $unitQuery, array $rivalIds): MatchResult
    {
        // 持ち主と受講者（持ち主はふつう受講者に入っているので、顔ぶれは受講者と同じになり、メモリの分を使い回せる）
        $scores = $this->bestScores([$owner->id, ...$rivalIds], $unitQuery, remember: true);
        $ownerScore = $scores[$owner->id] ?? null;
        unset($scores[$owner->id]);
        arsort($scores);
        $rivalId = array_key_first($scores);
        $margin = $ownerScore !== null && $rivalId !== null ? $ownerScore - $scores[$rivalId] : null;

        $accepted = $ownerScore !== null
            && $ownerScore >= $this->threshold
            && ($margin === null || $margin >= $this->margin);

        return new MatchResult($accepted, $owner->id, $rivalId, $ownerScore, $margin);
    }

    /**
     * 入校証なしの受付：先に $rosterIds（いまの授業の受講者）だけで照合し、本人と決まればそれを返す。
     * 決まらなければ（受講者でない・登録が足りない・似た人がいる）全校で照合する（identify()）。
     * 受講者は数十人なので、全校の索引を読まずに済むことが多く、比べる相手が少ないぶん取り違えも減る。
     *
     * @param list<int> $rosterIds
     * @param list<float> $unitQuery
     */
    public function identifyPreferring(array $rosterIds, array $unitQuery): MatchResult
    {
        if ($rosterIds !== []) {
            $result = $this->identifyWithin($rosterIds, $unitQuery);
            if ($result->accepted) {
                return $result;
            }
        }

        return $this->identify($unitQuery);
    }

    /**
     * 指定した生徒の中だけで照合する（全校の索引は読まない）
     *
     * @param list<int> $studentIds
     * @param list<float> $unitQuery
     */
    public function identifyWithin(array $studentIds, array $unitQuery): MatchResult
    {
        return $this->rank($this->bestScores($studentIds, $unitQuery, remember: true));
    }

    /**
     * 顔のみの受付：生徒ごとの平均ベクトルで上位 identifyCandidates 人に絞り、その人たちの写真とだけ照合する。
     * 1,000人×5枚なら、内積は 5,000 回から約 1,025 回に、読み込む量は約 20MB から約 4MB になる。
     *
     * @param list<float> $unitQuery
     */
    public function identify(array $unitQuery): MatchResult
    {
        $coarse = [];
        foreach ($this->centroids() as $studentId => $packed) {
            $vector = unpack('g*', $packed);
            if ($vector !== false) {
                $coarse[$studentId] = FaceVector::dot($unitQuery, array_values($vector));
            }
        }
        arsort($coarse);

        return $this->rank($this->bestScores(array_slice(array_keys($coarse), 0, $this->identifyCandidates), $unitQuery));
    }

    // 版が上がったあと、照合より先に作り直しておく（RebuildFaceIndex から呼ぶ）
    public function warm(): void
    {
        $this->centroids();
    }

    /**
     * 生徒ごとの類似度から、1位・2位・margin と、本人と認めるかを決める
     *
     * @param array<int, float> $scores
     */
    private function rank(array $scores): MatchResult
    {
        arsort($scores);
        $ids = array_keys($scores);
        $best = $ids[0] ?? null;
        $second = $ids[1] ?? null;
        $similarity = $best === null ? null : $scores[$best];
        $margin = $similarity === null || $second === null ? null : $similarity - $scores[$second];

        $accepted = $similarity !== null
            && $similarity >= $this->threshold
            && ($margin === null || $margin >= $this->margin);

        // 近かった順の候補（照合テストの画面に出す。受付では使わない）
        $candidates = [];
        foreach (array_slice($scores, 0, $this->displayCandidates, true) as $studentId => $score) {
            $candidates[] = ['student_id' => $studentId, 'similarity' => $score];
        }

        return new MatchResult($accepted, $best, $second, $similarity, $margin, $candidates);
    }

    /**
     * @param list<int> $studentIds
     * @param list<float> $unitQuery
     * @param bool $remember 受講者の顔ぶれのように、何度も同じ組み合わせで照合するなら true（復号した特徴量をメモリに置く）
     * @return array<int, float> 生徒ID => いちばん近い写真との類似度
     */
    private function bestScores(array $studentIds, array $unitQuery, bool $remember = false): array
    {
        if ($studentIds === []) {
            return [];
        }

        $ids = array_values(array_unique($studentIds));
        $samples = $remember ? $this->rosterSamples($ids) : $this->loadSamples($ids);

        $scores = [];
        foreach ($samples as $studentId => $vectors) {
            foreach ($vectors as $packed) {
                $vector = unpack('g*', $packed);
                if ($vector === false) {
                    continue;
                }
                $scores[$studentId] = max($scores[$studentId] ?? -1.0, FaceVector::dot($unitQuery, array_values($vector)));
            }
        }

        return $scores;
    }

    /**
     * 生徒ごとの、照合に使える写真の特徴量（float32 を連結したバイナリ文字列）。DB から読んで復号する
     * 停止中の生徒の写真は入れない
     *
     * @param list<int> $studentIds
     * @return array<int, list<string>> 生徒ID => 写真ごとの特徴量
     */
    private function loadSamples(array $studentIds): array
    {
        $samples = [];
        foreach (array_chunk($studentIds, 1000) as $chunk) {
            FaceSample::query()
                ->select(['id', 'student_id', 'embedding'])
                ->where('model_version', $this->modelVersion)
                ->whereIn('student_id', $chunk)
                ->whereHas('student', static fn (Builder $q) => $q->where('is_active', true))
                ->lazyById(200)
                ->each(function (FaceSample $sample) use (&$samples): void {
                    $embedding = $sample->embedding ?? []; // 読むたびに復号するので、1回だけ取り出す
                    if ($embedding !== []) {
                        $samples[$sample->student_id][] = pack('g*', ...$embedding);
                    }
                });
        }

        return $samples;
    }

    /**
     * 受講者の顔ぶれの特徴量。復号したものをプロセスのメモリか APCu に置いて使い回す（版番号＋顔ぶれごと）
     * 写真が rosterMemoryMaxSamples 枚より多い顔ぶれは、置かずに毎回読む（APCu を使い切らないように）
     *
     * @param list<int> $studentIds
     * @return array<int, list<string>>
     */
    private function rosterSamples(array $studentIds): array
    {
        if (! $this->usesProcessMemory() && ! $this->usesApcu()) {
            return $this->loadSamples($studentIds);
        }

        $sorted = $studentIds;
        sort($sorted);
        $key = "face_roster:{$this->modelVersion}:v{$this->version->current()}:".hash('sha256', implode(',', $sorted));

        if ($this->usesProcessMemory() && isset(self::$localRosters[$key])) {
            return self::$localRosters[$key];
        }
        if ($this->usesApcu()) {
            $success = false;
            $value = apcu_fetch($key, $success);
            if ($success && is_array($value)) {
                /** @var array<int, list<string>> $value */
                return $value;
            }
        }

        $samples = $this->loadSamples($studentIds);
        if (array_sum(array_map('count', $samples)) > $this->rosterMemoryMaxSamples) {
            return $samples;
        }
        if ($this->usesProcessMemory()) {
            // 新しい顔ぶれを先頭に入れ、ROSTER_SLOTS 組を超えた古いものは手放す
            self::$localRosters = array_slice([$key => $samples] + self::$localRosters, 0, self::ROSTER_SLOTS, true);
        }
        if ($this->usesApcu()) {
            apcu_store($key, $samples, $this->rosterMemoryTtlSeconds); // 入りきらないときは置かれないだけ
        }

        return $samples;
    }

    /**
     * 生徒ID => 平均ベクトル（float32 を連結したバイナリ文字列）
     * 版が上がった直後は、作り直すのを1つのリクエストに任せ、ほかのリクエストは直前の版を使う。
     * 直前の版に停止した生徒が残っていても、最終判定の bestScores() が DB で is_active を見直すので通らない。
     *
     * @return array<int, string>
     */
    private function centroids(): array
    {
        $key = "face_centroids_enc:{$this->modelVersion}:v{$this->version->current()}";
        $latestKey = "face_centroids_enc:{$this->modelVersion}:latest";

        $inMemory = $this->fromMemory($key);
        if ($inMemory !== null) {
            return $inMemory;
        }

        $cached = $this->decrypt($this->cache->get($key));
        if ($cached !== null) {
            return $this->toMemory($key, $cached);
        }

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->toMemory($key, $this->rebuild($key, $latestKey));
        }

        $lock = $store->lock("{$key}:build", $this->buildLockSeconds);
        if ($lock->get()) {
            try {
                return $this->toMemory($key, $this->rebuild($key, $latestKey));
            } finally {
                $lock->release();
            }
        }

        // ほかのリクエストが作り直している：直前の版があれば、待たずにそれを使う（メモリには置かない）
        $stale = $this->decrypt($this->cache->get($latestKey));
        if ($stale !== null) {
            return $stale;
        }

        // 直前の版もない（最初の1回）ときだけ、でき上がるのを待つ
        // 待っても終わらなければ、500 にせず、このリクエストで作る（同じ版を2回作ることになるが、照合は止めない）
        try {
            return $this->toMemory($key, $lock->block($this->buildWaitSeconds, function () use ($key, $latestKey): array {
                return $this->decrypt($this->cache->get($key)) ?? $this->rebuild($key, $latestKey);
            }));
        } catch (LockTimeoutException) {
            return $this->toMemory($key, $this->decrypt($this->cache->get($key)) ?? $this->rebuild($key, $latestKey));
        }
    }

    /** @return array<int, string> */
    private function rebuild(string $key, string $latestKey): array
    {
        $built = $this->buildCentroids();
        $payload = $this->encrypter->encryptString(serialize($built));
        $this->cache->put($key, $payload, now()->addDay());
        $this->cache->put($latestKey, $payload, now()->addWeek()); // 次に版が上がったときの「直前の版」

        return $built;
    }

    /**
     * プロセスのメモリか APCu に置いた平均ベクトル（なければ null）
     *
     * @return array<int, string>|null
     */
    private function fromMemory(string $key): ?array
    {
        if ($this->usesProcessMemory() && isset(self::$local[$key])) {
            return self::$local[$key];
        }
        if ($this->usesApcu()) {
            $success = false;
            $value = apcu_fetch($key, $success);
            if ($success && is_array($value)) {
                /** @var array<int, string> $value */
                if ($this->usesProcessMemory()) {
                    self::$local = [$key => $value];
                }

                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $centroids
     * @return array<int, string>
     */
    private function toMemory(string $key, array $centroids): array
    {
        if ($this->usesProcessMemory()) {
            self::$local = [$key => $centroids]; // いちばん新しい版だけを持つ（古い版の分のメモリは手放す）
        }
        if ($this->usesApcu()) {
            apcu_store($key, $centroids, $this->memoryTtlSeconds); // 入りきらないときは置かれないだけ
        }

        return $centroids;
    }

    private function usesApcu(): bool
    {
        return in_array($this->memory, ['auto', 'apcu'], true)
            && function_exists('apcu_enabled') && apcu_enabled();
    }

    private function usesProcessMemory(): bool
    {
        return $this->memory === 'process' || ($this->memory === 'auto' && ! $this->usesApcu());
    }

    /**
     * キャッシュから読んだ値を復号する。ない・形が違う・復号できない（APP_KEY を変えた）ときは null（作り直す）
     *
     * @return array<int, string>|null
     */
    private function decrypt(mixed $payload): ?array
    {
        if (! is_string($payload)) {
            return null;
        }
        try {
            $centroids = unserialize($this->encrypter->decryptString($payload), ['allowed_classes' => false]);
        } catch (DecryptException) {
            return null;
        }

        return is_array($centroids) ? $centroids : null;
    }

    /** @return array<int, string> */
    private function buildCentroids(): array
    {
        $sums = [];
        FaceSample::query()
            ->select(['id', 'student_id', 'embedding'])
            ->where('model_version', $this->modelVersion)
            ->whereHas('student', static fn (Builder $q) => $q->where('is_active', true))
            ->lazyById(500)
            ->each(function (FaceSample $sample) use (&$sums): void {
                $embedding = $sample->embedding ?? []; // 読むたびに復号するので、1回だけ取り出す
                $sum = $sums[$sample->student_id] ?? array_fill(0, count($embedding), 0.0);
                foreach ($embedding as $i => $x) {
                    $sum[$i] += $x;
                }
                $sums[$sample->student_id] = $sum;
            });

        return array_map(static function (array $sum): string {
            $norm = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $sum)));

            return pack('g*', ...array_map(static fn (float $x): float => $norm > 0.0 ? $x / $norm : 0.0, $sum));
        }, $sums);
    }
}