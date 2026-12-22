<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Models\FaceSample;
use App\Models\Student;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\Eloquent\Builder;

/**
 * 顔の照合（config/face.php の threshold・margin・index）
 *   verify()       … 入校証の持ち主と照合する（持ち主と、比べる相手＝受講者とそのそっくりさん）
 *   identifyAmong() … 入校証なし：決めた候補（受講者とそのそっくりさん）の中だけで照合する。全校では探さない
 *   identify()     … 全校の平均ベクトルで上位に絞ってから照合する（管理者の照合テストの画面だけで使う）
 *
 * どれも2段で比べる：生徒ごとの平均ベクトルで上位 identifyCandidates 人に絞り、その人たちの写真とだけ比べる
 *   受講者80人・1人5枚なら、内積は約400回から約105回に減る（写真をほどく unpack の回数も同じだけ減る）
 *   上位に絞った中で1位と2位の差（margin）を見る。2位以下にいる人は、平均ベクトルの段階で十分に遠い
 *
 * 候補の特徴量（平均ベクトルと写真）は、復号したものを「版番号＋候補の顔ぶれ」ごとにメモリに置いて使い回す（FaceMemory）
 *   1. このプロセスのメモリ（Octane・キューのワーカーのように、リクエストをまたいで動き続けるとき）
 *   2. APCu（PHP-FPM のワーカーどうしで共有。復号済みの値を置くので、ディスクには書かれない）
 *   置き場所は FaceMemory（コンテナの singleton）。以前の static プロパティと違い、テストのたびに空になる
 *   写真の追加・削除や、生徒の有効・停止が変わると版が上がるので、古い写真や停止した生徒は使われない。
 *   受講者の入れ替えは顔ぶれが変わるので、別のキーになる。
 *   授業が始まる前に warmCandidates() で用意しておけば、最初の生徒も待たされない（教室のカメラの授業の一覧の読み直し）
 *
 * 全校の平均ベクトル（identify()・そっくりさんの紐づけ FaceLookalikes が使う）の置き場所
 *   上の 1・2 と、3. キャッシュ（生体データ用の鍵で暗号化してから置く。FaceDataEncrypter。storage/framework/cache に平文の特徴量を残さない）
 *   1・2 はキーに版番号（FaceIndexVersion）を入れる。3 はキーを1つに決めて、中身に版番号を入れ、作り直すたびに上書きする
 *     （版ごとに別のキーにすると、file キャッシュでは前の版のファイルが残り続ける。消した生徒の特徴量が保持期間を過ぎても残り、ディスクも埋まる）
 *   どちらも、いまの版と違う索引は使わない（ほかのリクエストが作り直しているあいだだけ、直前の版を使う）。
 *   版が上がったら、RebuildFaceIndex（ジョブ）が先に作り直しておく。
 */
final class FaceIndex
{
    public function __construct(
        private readonly CacheRepository $cache, // 全校の索引の置き場所（中身に版番号が入るので、サーバーごとでもよい）
        // 全校の平均ベクトルは、暗号化してからキャッシュに置く（生体データ用の鍵。FaceDataEncrypter）
        //   使うのは encryptString()・decryptString() だけなので、その2つがある StringEncrypter で受け取る
        //   （Encrypter の契約にはこの2つがない。PHPStan が .env の APP_KEY に左右されずに確かめられるように）
        private readonly StringEncrypter $encrypter,
        private readonly FaceIndexVersion $version,
        private readonly FaceMemory $memory,     // 復号済みの平均ベクトルと候補の特徴量の置き場所（プロセスのメモリ・APCu）
        private readonly string $modelVersion,
        private readonly float $threshold,
        private readonly float $margin,
        private readonly int $identifyCandidates = 5, // 平均ベクトルで絞り込む人数
        private readonly int $displayCandidates = 3,  // identify() が返す候補の数（照合テストの画面に出す）
        private readonly int $buildLockSeconds = 60,  // 全校の索引の作り直しにかかる時間の上限（これを過ぎるとロックが外れる）
        private readonly int $buildWaitSeconds = 15,  // 最初の1回だけ、でき上がりを待つ時間
        private readonly int $memoryTtlSeconds = 3600,
        private readonly int $rosterMemoryTtlSeconds = 1800, // 候補の特徴量を APCu に置く秒数
        private readonly int $rosterMemoryMaxSamples = 2000, // これより写真の多い顔ぶれは、メモリに置かない
    ) {}

    /**
     * 入校証の持ち主と照合する（全校の索引は読まない）。
     * 持ち主の写真のいちばん近い類似度と、比べる相手（平均ベクトルで上位に絞った人の写真）のいちばん近い類似度を比べ、
     * 他人のほうが近い・差が小さければ不一致にする。比べる相手に、受講者のそっくりさんを入れておくと、
     * 受講者でないそっくりさん（双子など）が持ち主の入校証を使ったときにも気づける。
     *
     * @param  list<float>  $unitQuery  正規化済みの特徴量
     * @param  list<int>  $rivalIds  比べる相手（持ち主は含めない）
     */
    public function verify(Student $owner, array $unitQuery, array $rivalIds): MatchResult
    {
        // 持ち主と比べる相手（持ち主はふつう受講者に入っているので、顔ぶれは受付の候補と同じになり、メモリの分を使い回せる）
        $set = $this->candidateSet([$owner->id, ...$rivalIds]);
        $ownerScore = $this->bestSampleScore($set, $owner->id, $unitQuery);

        $scores = $this->narrowedScores($set, $unitQuery, exceptId: $owner->id);
        arsort($scores);
        $rivalId = array_key_first($scores);
        $margin = $ownerScore !== null && $rivalId !== null ? $ownerScore - $scores[$rivalId] : null;

        $accepted = $ownerScore !== null
            && $ownerScore >= $this->threshold
            && ($margin === null || $margin >= $this->margin);

        return new MatchResult($accepted, $owner->id, $rivalId, $ownerScore, $margin);
    }

    /**
     * 入校証なしの受付：候補（いまの授業の受講者と、そのそっくりさん）の中だけで照合する。
     * 候補にいなければ、全校では探さずに「一致しない」にする（受付の画面では、だれだったかを使わないため）。
     *
     * @param  list<int>  $candidateIds
     * @param  list<float>  $unitQuery
     */
    public function identifyAmong(array $candidateIds, array $unitQuery): MatchResult
    {
        if ($candidateIds === []) {
            return $this->rank([]);
        }

        return $this->rank($this->narrowedScores($this->candidateSet($candidateIds), $unitQuery));
    }

    /**
     * 全校で照合する（管理者の照合テストの画面）：全校の平均ベクトルで上位 identifyCandidates 人に絞り、その人たちの写真とだけ照合する。
     * 1,000人×5枚なら、内積は 5,000 回から約 1,025 回に、読み込む量は約 20MB から約 4MB になる。
     *
     * @param  list<float>  $unitQuery
     */
    public function identify(array $unitQuery): MatchResult
    {
        $coarse = $this->centroidScores($this->centroids(), $unitQuery);
        $top = array_slice(array_keys($coarse), 0, $this->identifyCandidates);
        $set = ['centroids' => [], 'samples' => $this->loadSamples($top)];

        $scores = [];
        foreach ($top as $studentId) {
            $score = $this->bestSampleScore($set, $studentId, $unitQuery);
            if ($score !== null) {
                $scores[$studentId] = $score;
            }
        }

        return $this->rank($scores);
    }

    // 版が上がったあと、照合テストやそっくりさんの紐づけより先に、全校の索引を作り直しておく（RebuildFaceIndex から呼ぶ）
    public function warm(): void
    {
        $this->currentCentroids();
    }

    /**
     * 候補の特徴量を、前もってメモリに置いておく（授業が始まる前。教室のカメラの授業の一覧の読み直し・先生の受付の画面）
     * 次のリクエストまで残る場所（APCu か、memory が process のときのプロセスのメモリ）がなければ、何もしない
     * （PHP-FPM で APCu がないと、プロセスのメモリはリクエストの終わりで消えるので、用意しても使われない）
     *
     * @param  list<int>  $candidateIds
     */
    public function warmCandidates(array $candidateIds): void
    {
        if ($candidateIds !== [] && $this->memory->keepsAcrossRequests()) {
            $this->candidateSet($candidateIds);
        }
    }

    /**
     * いまの版の、全校の平均ベクトル（生徒ID => float32 を連結したバイナリ文字列）
     * そっくりさんの紐づけ（FaceLookalikes）が使う。直前の版で代わりにすることはせず、なければ作る
     *
     * @return array<int, string>
     */
    public function currentCentroids(): array
    {
        $version = $this->version->current(fresh: true);

        $found = $this->memory->centroids($this->memoryKey($version)) ?? $this->stored($version);
        if ($found !== null) {
            return $this->toMemory($version, $found);
        }

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->toMemory($version, $this->rebuild($version));
        }

        // ほかのリクエストが作っていれば、でき上がるのを待つ（待っても終わらなければ、ここで作る）
        try {
            return $this->toMemory($version, $store->lock($this->cacheKey().':build', $this->buildLockSeconds)->block(
                $this->buildWaitSeconds,
                fn (): array => $this->stored($version) ?? $this->rebuild($version),
            ));
        } catch (LockTimeoutException) {
            return $this->toMemory($version, $this->stored($version) ?? $this->rebuild($version));
        }
    }

    /**
     * 生徒ごとの類似度から、1位・2位・margin と、本人と認めるかを決める
     *
     * @param  array<int, float>  $scores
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
     * 2段で比べる：平均ベクトルで上位 identifyCandidates 人に絞り、その人たちの写真のいちばん近い類似度を返す
     *
     * @param  array{centroids: array<int, string>, samples: array<int, list<string>>}  $set
     * @param  list<float>  $unitQuery
     * @return array<int, float> 生徒ID => いちばん近い写真との類似度（写真のない生徒は入らない）
     */
    private function narrowedScores(array $set, array $unitQuery, ?int $exceptId = null): array
    {
        $centroids = $set['centroids'];
        if ($exceptId !== null) {
            unset($centroids[$exceptId]);
        }
        $coarse = $this->centroidScores($centroids, $unitQuery);

        $scores = [];
        foreach (array_slice(array_keys($coarse), 0, $this->identifyCandidates) as $studentId) {
            $score = $this->bestSampleScore($set, $studentId, $unitQuery);
            if ($score !== null) {
                $scores[$studentId] = $score;
            }
        }

        return $scores;
    }

    /**
     * 平均ベクトルとの類似度（近い順）
     *
     * @param  array<int, string>  $centroids
     * @param  list<float>  $unitQuery
     * @return array<int, float>
     */
    private function centroidScores(array $centroids, array $unitQuery): array
    {
        $coarse = [];
        foreach ($centroids as $studentId => $packed) {
            $vector = unpack('g*', $packed);
            if ($vector !== false) {
                $coarse[$studentId] = FaceVector::dot($unitQuery, array_values($vector));
            }
        }
        arsort($coarse);

        return $coarse;
    }

    /**
     * その生徒の写真のうち、いちばん近い類似度（写真がなければ null）
     *
     * @param  array{centroids: array<int, string>, samples: array<int, list<string>>}  $set
     * @param  list<float>  $unitQuery
     */
    private function bestSampleScore(array $set, int $studentId, array $unitQuery): ?float
    {
        $best = null;
        foreach ($set['samples'][$studentId] ?? [] as $packed) {
            $vector = unpack('g*', $packed);
            if ($vector !== false) {
                $score = FaceVector::dot($unitQuery, array_values($vector));
                $best = $best === null ? $score : max($best, $score);
            }
        }

        return $best;
    }

    /**
     * 生徒ごとの、照合に使える写真の特徴量（float32 を連結したバイナリ文字列）。DB から読んで復号する
     * 停止中の生徒の写真は入れない
     *
     * @param  list<int>  $studentIds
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
     * 候補の顔ぶれの特徴量（写真と、写真から求めた平均ベクトル）。
     * 復号したものをプロセスのメモリか APCu に置いて使い回す（版番号＋顔ぶれごと）
     * 写真が rosterMemoryMaxSamples 枚より多い顔ぶれは、置かずに毎回読む（APCu を使い切らないように）
     *
     * @param  list<int>  $studentIds
     * @return array{centroids: array<int, string>, samples: array<int, list<string>>}
     */
    private function candidateSet(array $studentIds): array
    {
        $ids = array_values(array_unique($studentIds));
        $useMemory = $this->memory->usesProcessMemory() || $this->memory->usesApcu();

        $key = null;
        if ($useMemory) {
            $sorted = $ids;
            sort($sorted);
            $key = "face_candidates:{$this->modelVersion}:v{$this->version->current()}:".hash('sha256', implode(',', $sorted));

            $found = $this->memory->candidates($key);
            if ($found !== null) {
                return $found;
            }
        }

        $samples = $this->loadSamples($ids);
        $set = ['centroids' => array_map(self::centroidOf(...), $samples), 'samples' => $samples];

        if ($key === null || array_sum(array_map('count', $samples)) > $this->rosterMemoryMaxSamples) {
            return $set;
        }
        $this->memory->putCandidates($key, $set, $this->rosterMemoryTtlSeconds);

        return $set;
    }

    /**
     * 写真の特徴量の平均を、長さ1にしたもの（float32 を連結したバイナリ文字列）
     *
     * @param  list<string>  $packedSamples
     */
    private static function centroidOf(array $packedSamples): string
    {
        $sum = [];
        foreach ($packedSamples as $packed) {
            $vector = unpack('g*', $packed);
            if ($vector === false) {
                continue;
            }
            foreach (array_values($vector) as $i => $x) {
                $sum[$i] = ($sum[$i] ?? 0.0) + $x;
            }
        }

        return self::packUnit($sum);
    }

    /** @param array<int, float> $sum */
    private static function packUnit(array $sum): string
    {
        $norm = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $sum)));

        return pack('g*', ...array_map(static fn (float $x): float => $norm > 0.0 ? $x / $norm : 0.0, array_values($sum)));
    }

    /**
     * 全校の平均ベクトル（identify() が使う）
     * 版が上がった直後は、作り直すのを1つのリクエストに任せ、ほかのリクエストは直前の版を使う。
     * 直前の版に停止した生徒が残っていても、写真を読むときに DB で is_active を見直すので通らない。
     *
     * @return array<int, string>
     */
    private function centroids(): array
    {
        $inMemory = $this->memory->centroids($this->memoryKey($this->version->current()));
        if ($inMemory !== null) {
            return $inMemory;
        }

        // ここからは DB の版を読み直す（数秒だけ置いてある前の版で作り直して、新しい索引を上書きしないように）
        $version = $this->version->current(fresh: true);
        $cached = $this->stored($version);
        if ($cached !== null) {
            return $this->toMemory($version, $cached);
        }

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->toMemory($version, $this->rebuild($version));
        }

        $lock = $store->lock($this->cacheKey().':build', $this->buildLockSeconds);
        if ($lock->get()) {
            try {
                // ロックを取るまでの間に、ほかのリクエストが作り終えていることもある
                return $this->toMemory($version, $this->stored($version) ?? $this->rebuild($version));
            } finally {
                $lock->release();
            }
        }

        // ほかのリクエストが作り直している：置いてあるのが直前の版でも、待たずにそれを使う（メモリには置かない）
        $stale = $this->stored(null);
        if ($stale !== null) {
            return $stale;
        }

        // 直前の版もない（最初の1回）ときだけ、でき上がるのを待つ
        // 待っても終わらなければ、500 にせず、このリクエストで作る（同じ版を2回作ることになるが、照合は止めない）
        try {
            return $this->toMemory($version, $lock->block(
                $this->buildWaitSeconds,
                fn (): array => $this->stored($version) ?? $this->rebuild($version),
            ));
        } catch (LockTimeoutException) {
            return $this->toMemory($version, $this->stored($version) ?? $this->rebuild($version));
        }
    }

    // メモリ（プロセスのメモリ・APCu）に置くときのキー（版ごと。前の版は、期限が来るか、入れ替わると消える）
    private function memoryKey(int $version): string
    {
        return "{$this->cacheKey()}:v{$version}";
    }

    // キャッシュに置くときのキー（いつも同じ。版は中身に入れて、作り直すたびに上書きする）
    private function cacheKey(): string
    {
        return "face_centroids_enc:{$this->modelVersion}";
    }

    /**
     * キャッシュに置いてある全校の平均ベクトル（ない・版が違う・読めないときは null）
     *
     * @param  int|null  $version  この版のものだけ（null なら、どの版でもよい）
     * @return array<int, string>|null
     */
    private function stored(?int $version): ?array
    {
        $value = $this->cache->get($this->cacheKey());
        if (! is_array($value) || ($version !== null && ($value['version'] ?? null) !== $version)) {
            return null;
        }

        return $this->decrypt($value['payload'] ?? null);
    }

    /** @return array<int, string> */
    private function rebuild(int $version): array
    {
        $built = $this->buildCentroids();
        $this->cache->put($this->cacheKey(), [
            'version' => $version,
            'payload' => $this->encrypter->encryptString(serialize($built)),
        ], now()->addWeek());

        return $built;
    }

    /**
     * 全校の平均ベクトルを、プロセスのメモリか APCu に置いて、そのまま返す（FaceMemory）
     *
     * @param  array<int, string>  $centroids
     * @return array<int, string>
     */
    private function toMemory(int $version, array $centroids): array
    {
        $this->memory->putCentroids($this->memoryKey($version), $centroids, $this->memoryTtlSeconds);

        return $centroids;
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

        return array_map(self::packUnit(...), $sums);
    }
}
