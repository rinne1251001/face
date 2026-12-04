<?php

namespace App\Services;

use App\Models\FaceSample;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * ベクトルの正規化、コサイン類似度計算、キャッシュ制御
 */
class FaceMatcher
{
    /**
     * 受け取った配列を検証し、長さ1に正規化した float 配列を返す
     * 明るい部屋は数値が大きくなり暗い部屋では小さくなるので、1に揃えることで比較しやすくする
     * 1に揃えるとコサイン類似度（2つのベクトルの方向の近さを表す指標）をかけ算で求められるようになる
     * $raw（顔の特徴を入れたデータ配列）が正しい配列か検証するためにmixedというデータ型で受け取っている
     *
     * @return list<float>
     */
    public static function toUnitVector(mixed $raw, string $field = 'embedding'): array
    {
        // 配列でない、連想配列（リスト形式でない）、次元数（要素数）が設定範囲外なら終了
        $count = is_array($raw) ? count($raw) : 0;
        if (! is_array($raw) || ! array_is_list($raw) || $count < config('face.min_dimension') || $count > config('face.max_dimension')) {
            throw ValidationException::withMessages([$field => '特徴量の形式が正しくありません。']);
        }

        // すべての要素の二乗和を求める
        $sum = 0.0;
        foreach ($raw as $x) {
            if (! is_int($x) && ! is_float($x)) {
                throw ValidationException::withMessages([$field => '特徴量に数値以外が含まれています。']);
            }
            $sum += $x * $x;
        }
        if ($sum <= 0.0 || ! is_finite($sum)) {
            throw ValidationException::withMessages([$field => '特徴量が不正です。']);
        }

        // ルートをかぶせて実際のベクトルの長さに戻す
        $norm = sqrt($sum);

        // 特徴ベクトルを1にする（例：[3, 4]→[0.6, 0.8]のように同じ比率で三平方の定理で計算すると1になる）
        return array_map(fn ($x) => $x / $norm, $raw);
    }

    /**
     * 画面に返す生徒の情報（特徴量などは含めない）
     * 照合テストと出席受付の両方で使う
     *
     * @return array{id: int, name: string, student_number: string, class_name: string|null}|null
     */
    public static function summary(?Student $student): ?array
    {
        if (! $student) {
            return null;
        }

        return [
            'id' => $student->id,
            'name' => $student->name,
            'student_number' => $student->student_number,
            'class_name' => $student->currentEnrollment?->schoolClass?->name,   // 今年度のクラス（クラスが未定、または今年度に在籍していなければ null）
        ];
    }

    /**
     * 登録データと照合し、最も近い人物と判定結果を返す
     * 正規化済み同士なので、ドット積 = コサイン類似度
     *
     * @param  list<float>  $unitQuery  toUnitVector() で正規化した特徴量
     * @return array{
     *     accepted: bool,
     *     student: Student|null,
     *     best_student_id: int|null,
     *     second_student_id: int|null,
     *     similarity: float|null,
     *     margin: float|null,
     *     candidates: list<array{student: Student|null, similarity: float}>
     * }
     */
    public function match(array $unitQuery, string $modelVersion): array
    {
        /**
         * キャッシュに保存した登録データと同じ精度（32bit）に揃えるため、照合する側も32bitに変換する
         *
         * ①64bitのデータを32bitの圧縮されたデータに変換
         * ②unpack()でPHPの配列に復元してPHPが計算で扱える数値配列に戻す
         * ③その数値配列の要素数を取得する
         *
         * なお、キーは1始まりになる
         */
        $q = unpack('g*', pack('g*', ...$unitQuery));
        // unpack() は失敗すると false を返す（ふつうは起きないが、起きたら計算せずに止める）
        if ($q === false) {
            throw new \RuntimeException('特徴量を32bitに変換できませんでした。');
        }
        $dim = count($q);
        $scores = [];

        /**
         * 全員分と照合してスコアを$scores配列に代入
         * indexメソッドに人物ID => 登録されたバイナリベクトル（２進数のデータの並び）の配列を取得し人物ごとにループ
         */
        foreach ($this->index($modelVersion) as $studentId => $vectors) {
            $best = null;
            foreach ($vectors as $packed) {
                $v = unpack('g*', $packed);
                // 読み取れないデータ（false）や、次元数が違うデータは飛ばす
                if ($v === false || count($v) !== $dim) {
                    continue;
                }
                $s = 0.0;
                for ($i = 1; $i <= $dim; $i++) {
                    $s += $q[$i] * $v[$i];
                }
                $best = max($best ?? $s, $s); // 人物ごとに最も近いサンプルを採用
            }
            if ($best !== null) {
                $scores[$studentId] = $best;
            }
        }

        // 降順に並び替えて上位３つのスコアと人物IDを取得
        arsort($scores);
        $top = array_slice($scores, 0, 3, true);
        $ids = array_keys($top);

        // 1位の人物ID＆スコアを取得 or 該当者がいなければnull
        $bestId = $ids[0] ?? null;
        $bestScore = $bestId !== null ? $top[$bestId] : null;

        // 1位と2位のスコアの差を計算
        $margin = isset($ids[1]) ? $bestScore - $top[$ids[1]] : null;

        // 1位のスコアが閾値(config/face.phpに明記)以上＆1位と2位の人物の類似度の差が閾値以上、2位が存在しないならtrue
        $accepted = $bestScore !== null
            && $bestScore >= config('face.threshold')
            && ($margin === null || $margin >= config('face.margin'));

        // （クラスは今年度の在籍から引く）
        $students = Student::with('currentEnrollment.schoolClass')->whereIn('id', $ids)->get()->keyBy('id');

        // 顔照合の結果を取りまとめた連想配列（レスポンスデータ）
        return [
            // 本人かどうか（true/false）
            'accepted' => $accepted,
            // 1位のStudentオブジェクト
            'student' => $accepted ? $students->get($bestId) : null,
            // 1位の人物ID
            'best_student_id' => $bestId,
            // 2位の人物ID（margin の相手。照合ログに残して、そっくり一覧で使う）
            'second_student_id' => $ids[1] ?? null,
            // 1位のスコア
            'similarity' => $bestScore,
            // 1位と2位のスコア差
            'margin' => $margin,
            // 3位までの候補者情報の配列
            'candidates' => array_map(
                fn ($id) => ['student' => $students->get($id), 'similarity' => $top[$id]],
                $ids,
            ),
        ];
    }

    // 登録品質：登録した写真どうしが、照合で「同じ人」と認められるくらい似ているか
    //   顔写真の一覧（FaceSampleController）と、生徒一覧の「良い・ふつう・要再登録」の絞り込み（StudentController）で使う
    //   写真ごとに、同じ生徒のほかの写真との類似度のうち一番高いものを出し、照合のしきい値（config の face.threshold）以上なら合格
    //   （照合と同じ考え方：照合では、生徒ごとに一番近い写真の類似度を使う）
    //   使うのは、今の照合モデルの写真だけ（古いモデルの写真は照合に使われないため）
    /**
     * @param  Collection<int, FaceSample>  $samples  生徒1人分の写真（embedding と model_version を読み込んでおく）
     * @return array{level: string, label: string, passed: int, usable: int, scores: array<int, float>}
     *   level … none（今のモデルの写真がない）／few（1枚だけで判定できない）／good／fair／poor
     *   scores … 写真ID => 一番似ているほかの写真との類似度（一覧で、低い写真に印を付ける）
     */
    public function quality(Collection $samples): array
    {
        $usable = $samples->where('model_version', config('face.model_version'))->values();
        $result = ['passed' => 0, 'usable' => $usable->count(), 'scores' => []];

        if ($usable->count() < 2) {
            return $result + ($usable->isEmpty()
                ? ['level' => 'none', 'label' => '未登録']
                : ['level' => 'few', 'label' => '1枚だけ（2枚以上で判定）']);
        }

        // 写真ID => 特徴量（$sample->embedding は読むたびに JSON から作り直されて遅いので、先に1回だけ取り出す）
        $vectors = $usable->mapWithKeys(fn (FaceSample $sample) => [$sample->id => $sample->embedding])->all();

        foreach ($vectors as $id => $vector) {
            $best = null;
            foreach ($vectors as $otherId => $other) {
                if ($otherId === $id || count($other) !== count($vector)) {
                    continue;
                }
                // 登録した特徴量は長さ1にそろえてあるので、内積 = コサイン類似度
                $dot = 0.0;
                foreach ($vector as $i => $value) {
                    $dot += $value * $other[$i];
                }
                $best = max($best ?? $dot, $dot);
            }
            if ($best !== null) {
                $result['scores'][$id] = round($best, 3);
                $result['passed'] += $best >= config('face.threshold') ? 1 : 0;
            }
        }

        $level = match (true) {
            $result['passed'] === $usable->count() => 'good',
            $result['passed'] * 2 >= $usable->count() => 'fair',
            default => 'poor',
        };
        $label = ['good' => '良い', 'fair' => 'ふつう', 'poor' => '要再登録'][$level];

        return $result + ['level' => $level, 'label' => "{$label}（{$result['passed']}/{$usable->count()}枚）"];
    }

    // 生徒ごとの登録品質（生徒ID => good／fair／poor）。今のモデルの写真が2枚以上ある生徒だけ（1枚以下は判定できないので入らない）
    // 生徒一覧の「良い・ふつう・要再登録」の絞り込み（StudentController）で使う
    //
    // 判定は写真の特徴量の計算がいるので（1人ずつ quality() を呼ぶと遅い）、結果を生徒ごとにキャッシュしておく
    //   キャッシュのキーに「写真の枚数」と「いちばん新しい写真の ID」を入れる
    //     ・写真を足す → 新しい ID ができるので、いちばん新しい写真の ID が変わる
    //     ・写真を消す → 枚数が減る
    //   なので、写真が変わればキーが変わり、その生徒だけ自然に計算し直しになる（写真を消したときにキャッシュを消す処理はいらない）
    //   しきい値（face.threshold）やモデルを変えたときも、キーが変わるので計算し直しになる
    //   使われなくなった古いキーは、30日で期限切れになる
    /**
     * @param  Builder<Student>  $students  判定する生徒（生徒の ID だけを select したクエリ）
     * @return array<int, string>
     */
    public function qualityLevels(Builder $students): array
    {
        $version = config('face.model_version');
        $threshold = config('face.threshold');

        // 生徒ごとの、今のモデルの写真の枚数と、いちばん新しい写真の ID（2枚以上ある生徒だけ）。特徴量は読み込まない
        $stats = FaceSample::query()
            ->whereIn('student_id', $students)
            ->where('model_version', $version)
            ->groupBy('student_id')
            ->havingRaw('count(*) >= 2')
            ->selectRaw('student_id, count(*) as photos, max(id) as last_id')
            ->toBase()
            ->get();

        $levels = [];
        // 200人ずつ（キャッシュの読み書きと、写真の読み込みを、200人ごとにまとめてする）
        foreach ($stats->chunk(200) as $chunk) {
            // 生徒ID => キャッシュのキー（例：face_quality:human-3.3.6-faceres:0.75:12:5:340 … 生徒12・写真5枚・いちばん新しい写真の ID 340）
            $keys = $chunk->mapWithKeys(fn ($row) => [
                (int) $row->student_id => "face_quality:{$version}:{$threshold}:{$row->student_id}:{$row->photos}:{$row->last_id}",
            ])->all();
            $cached = Cache::many(array_values($keys)); // まとめて読む（SQL 1回）

            $missing = []; // キャッシュになかった生徒
            foreach ($keys as $studentId => $key) {
                if (is_string($cached[$key] ?? null)) {
                    $levels[$studentId] = $cached[$key];
                } else {
                    $missing[] = $studentId;
                }
            }
            if ($missing === []) {
                continue;
            }

            // キャッシュになかった生徒だけ、写真を読み込んで判定し、キャッシュに入れる
            $computed = []; // キャッシュのキー => level
            FaceSample::query()
                ->select(['id', 'student_id', 'embedding', 'model_version'])
                ->whereIn('student_id', $missing)
                ->where('model_version', $version)
                ->orderBy('id')
                ->get()
                ->groupBy('student_id')
                ->each(function (Collection $samples, int $studentId) use ($keys, &$levels, &$computed) {
                    $level = $this->quality($samples)['level'];
                    $levels[$studentId] = $level;
                    $computed[$keys[$studentId]] = $level;
                });
            Cache::putMany($computed, now()->addDays(30)); // まとめて書く（SQL 1回）
        }

        return $levels;
    }

    /**
     * 照合用データ（人物ID => float32バイナリの配列）
     * バイナリを含むので file キャッシュに保存する
     *
     * @return array<int, list<string>>
     */
    public function index(string $modelVersion): array
    {
        // データベースに保存されている顔データをfileに永久キャッシュする
        return Cache::store('file')->rememberForever($this->cacheKey($modelVersion), function () use ($modelVersion) {
            $index = [];
            // 人物の顔データを500件ずつ取得
            FaceSample::query()
                ->select(['id', 'student_id', 'embedding'])
                ->where('model_version', $modelVersion)
                ->whereHas('student', fn ($q) => $q->where('is_active', true))
                ->lazyById(500)
                ->each(function (FaceSample $sample) use (&$index) {
                    $index[$sample->student_id][] = pack('g*', ...$sample->embedding);
                });

            return $index;
        });
    }

    /**
     * 顔写真の追加・削除や人物の有効/無効化が更新された際、古い照合インデックスキャッシュを削除して最新状態に更新する
     * 登録・削除・人物の更新のあとに呼ぶ
     */
    public function flush(): void
    {
        Cache::store('file')->forget($this->cacheKey(config('face.model_version')));
    }

    // モデルバージョンごとのキャッシュ用キー文字列を生成
    private function cacheKey(string $modelVersion): string
    {
        return 'face_index:'.$modelVersion;
    }
}