<?php

declare(strict_types=1);

namespace App\Services\Face;

/**
 * 照合で使う値を、リクエストをまたいで置いておく場所（config/face.php の index.memory）
 *   ・全校の平均ベクトル（FaceIndex。いちばん新しい版の1つだけ）
 *   ・受付の候補の特徴量（FaceIndex。「版番号＋候補の顔ぶれ」ごとに、新しいものから CANDIDATE_SLOTS 組まで）
 *   ・照合の索引の版（FaceIndexVersion。cacheSeconds 秒だけ）
 *   置き場所は、このプロセスのメモリ（Octane・キューのワーカー）と APCu（PHP-FPM のワーカーどうしで共有）
 *
 * 以前は FaceIndex・FaceIndexVersion の static プロパティに置いていた。
 *   static だと、同じプロセスで動くテストどうしで値が残り、どこからも空にできなかった。
 *   このクラスはコンテナの singleton にする（AppServiceProvider）。アプリを作り直せば空になり、flush() でも空にできる
 *   Octane・キューのワーカーでは、同じプロセスのリクエストどうしで使い回す（これまでと同じ）
 *
 * APCu には復号済みの特徴量が入る（ディスクには書かれない）。APCu は同じ PHP-FPM のプールのアプリどうしで共有されるので、
 * このアプリだけのプールで動かす
 */
final class FaceMemory
{
    private const CANDIDATE_SLOTS = 8;

    private const VERSION_APCU_KEY = 'face_index_version';

    /** @var array<string, array<int, string>> 全校の平均ベクトル（いちばん新しい版の1つだけ） */
    private array $centroids = [];

    /** @var array<string, array{centroids: array<int, string>, samples: array<int, list<string>>}> 受付の候補の特徴量（新しいものから CANDIDATE_SLOTS 組まで） */
    private array $candidates = [];

    /** @var array{0: int, 1: float}|null 最後に読んだ照合の索引の版と、読んだ時刻（秒） */
    private ?array $version = null;

    /**
     * @param  string  $mode  auto … APCu が使えれば APCu、使えなければプロセスのメモリ ／ apcu … APCu だけ ／
     *                        process … プロセスのメモリだけ ／ none … 置かない（照合の索引の版は、APCu があれば APCu にも置く）
     */
    public function __construct(private readonly string $mode = 'auto') {}

    // ---------- 全校の平均ベクトル ----------

    /** @return array<int, string>|null */
    public function centroids(string $key): ?array
    {
        if ($this->usesProcessMemory() && isset($this->centroids[$key])) {
            return $this->centroids[$key];
        }
        if ($this->usesApcu()) {
            $value = $this->apcuFetch($key);
            if (is_array($value)) {
                /** @var array<int, string> $value */
                if ($this->usesProcessMemory()) {
                    $this->centroids = [$key => $value];
                }

                return $value;
            }
        }

        return null;
    }

    /** @param  array<int, string>  $centroids */
    public function putCentroids(string $key, array $centroids, int $ttlSeconds): void
    {
        if ($this->usesProcessMemory()) {
            $this->centroids = [$key => $centroids]; // いちばん新しい版だけを持つ（古い版の分のメモリは手放す）
        }
        if ($this->usesApcu()) {
            apcu_store($key, $centroids, $ttlSeconds); // 入りきらないときは置かれないだけ
        }
    }

    // ---------- 受付の候補の特徴量 ----------

    /** @return array{centroids: array<int, string>, samples: array<int, list<string>>}|null */
    public function candidates(string $key): ?array
    {
        if ($this->usesProcessMemory() && isset($this->candidates[$key])) {
            return $this->candidates[$key];
        }
        if ($this->usesApcu()) {
            $value = $this->apcuFetch($key);
            if (is_array($value) && isset($value['centroids'], $value['samples'])) {
                /** @var array{centroids: array<int, string>, samples: array<int, list<string>>} $value */
                return $value;
            }
        }

        return null;
    }

    /** @param  array{centroids: array<int, string>, samples: array<int, list<string>>}  $set */
    public function putCandidates(string $key, array $set, int $ttlSeconds): void
    {
        if ($this->usesProcessMemory()) {
            // 新しい顔ぶれを先頭に入れ、CANDIDATE_SLOTS 組を超えた古いものは手放す
            $this->candidates = array_slice([$key => $set] + $this->candidates, 0, self::CANDIDATE_SLOTS, true);
        }
        if ($this->usesApcu()) {
            apcu_store($key, $set, $ttlSeconds); // 入りきらないときは置かれないだけ
        }
    }

    // ---------- 照合の索引の版 ----------

    // 置いてある版（$cacheSeconds 秒より前に読んだものは使わない。なければ null）
    public function version(float $now, int $cacheSeconds): ?int
    {
        if ($cacheSeconds <= 0) {
            return null;
        }
        if ($this->version !== null && $now - $this->version[1] < $cacheSeconds) {
            return $this->version[0];
        }
        if ($this->apcuAvailable()) {
            $value = $this->apcuFetch(self::VERSION_APCU_KEY);
            if (is_int($value)) {
                $this->version = [$value, $now];

                return $value;
            }
        }

        return null;
    }

    public function putVersion(int $version, float $now, int $cacheSeconds): void
    {
        if ($cacheSeconds <= 0) {
            return;
        }
        $this->version = [$version, $now];
        if ($this->apcuAvailable()) {
            apcu_store(self::VERSION_APCU_KEY, $version, $cacheSeconds);
        }
    }

    // 版を上げたとき：このプロセスは、次から DB の版を読む（ほかのプロセスは、置いた秒数がたってから）
    public function forgetVersion(): void
    {
        $this->version = null;
        if ($this->apcuAvailable()) {
            apcu_delete(self::VERSION_APCU_KEY);
        }
    }

    // ---------- そのほか ----------

    // 次のリクエストまで残る場所があるか（ないと、前もって用意しても使われない。FaceIndex::warmCandidates()）
    public function keepsAcrossRequests(): bool
    {
        return $this->usesApcu() || $this->mode === 'process';
    }

    // このプロセスのメモリを空にする（テスト・Octane で必要なとき。APCu はほかのプロセスと共有なので消さない）
    public function flush(): void
    {
        $this->centroids = [];
        $this->candidates = [];
        $this->version = null;
    }

    public function usesApcu(): bool
    {
        return in_array($this->mode, ['auto', 'apcu'], true) && $this->apcuAvailable();
    }

    public function usesProcessMemory(): bool
    {
        return $this->mode === 'process' || ($this->mode === 'auto' && ! $this->usesApcu());
    }

    private function apcuAvailable(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    private function apcuFetch(string $key): mixed
    {
        $success = false;
        $value = apcu_fetch($key, $success);

        return $success ? $value : null;
    }
}
