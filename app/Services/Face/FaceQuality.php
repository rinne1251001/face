<?php

declare(strict_types=1);

namespace App\Services\Face;

use App\Models\FaceSample;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use stdClass;

/**
 * 顔写真の登録品質：登録した写真どうしが、照合で「同じ人」と認められるくらい似ているか
 *   顔写真の一覧（FaceSampleController）と、生徒一覧の「良い・ふつう・要再登録」の絞り込み（StudentController）で使う
 *   写真ごとに、同じ生徒のほかの写真との類似度のうち一番高いものを出し、照合のしきい値（config の face.threshold）以上なら合格
 *   （照合と同じ考え方：照合では、生徒ごとに一番近い写真の類似度を使う）
 *   使うのは、今の照合モデルの写真だけ（古いモデルの写真は照合に使われないため）
 */
final class FaceQuality
{
    private const CACHE_DAYS = 30;  // levels() の結果をキャッシュしておく日数（使われなくなった古いキーが消えるまで）

    private const CHUNK_SIZE = 200; // levels() で、キャッシュの読み書きと写真の読み込みをまとめてする人数

    /**
     * 生徒1人分の写真の登録品質
     *
     * @param  Collection<int, FaceSample>  $samples  生徒1人分の写真（embedding と model_version を読み込んでおく）
     * @return array{level: string, label: string, passed: int, usable: int, scores: array<int, float>}
     *                                                                                                  level … none（今のモデルの写真がない）／few（1枚だけで判定できない）／good／fair／poor
     *                                                                                                  scores … 写真ID => 一番似ているほかの写真との類似度（一覧で、低い写真に印を付ける）
     */
    public function of(Collection $samples): array
    {
        $usable = $samples->where('model_version', config('face.model_version'))->values();
        $result = ['passed' => 0, 'usable' => $usable->count(), 'scores' => []];

        if ($usable->count() < 2) {
            return $result + ($usable->isEmpty()
                ? ['level' => 'none', 'label' => '未登録']
                : ['level' => 'few', 'label' => '1枚だけ（2枚以上で判定）']);
        }

        // 写真ID => 特徴量（$sample->embedding は読むたびに暗号を解いて作り直されて遅いので、先に1回だけ取り出す）
        /** @var array<int, list<float>> $vectors */
        $vectors = $usable->mapWithKeys(static fn (FaceSample $sample): array => [$sample->id => $sample->embedding ?? []])->all();
        $threshold = config()->float('face.threshold');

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
                $result['passed'] += $best >= $threshold ? 1 : 0;
            }
        }

        $level = match (true) {
            $result['passed'] === $usable->count() => 'good',
            $usable->count() <= $result['passed'] * 2 => 'fair',
            default => 'poor',
        };
        $label = ['good' => '良い', 'fair' => 'ふつう', 'poor' => '要再登録'][$level];

        return $result + ['level' => $level, 'label' => "{$label}（{$result['passed']}/{$usable->count()}枚）"];
    }

    /**
     * 生徒ごとの登録品質（生徒ID => good／fair／poor）。今のモデルの写真が2枚以上ある生徒だけ（1枚以下は判定できないので入らない）
     * 生徒一覧の「良い・ふつう・要再登録」の絞り込み（StudentController）で使う
     *
     * 判定は写真の特徴量の計算がいるので（1人ずつ of() を呼ぶと遅い）、結果を生徒ごとにキャッシュしておく
     *   キャッシュのキーに「写真の枚数」と「いちばん新しい写真の ID」を入れる
     *     ・写真を足す → 新しい ID ができるので、いちばん新しい写真の ID が変わる
     *     ・写真を消す → 枚数が減る
     *   なので、写真が変わればキーが変わり、その生徒だけ自然に計算し直しになる（写真を消したときにキャッシュを消す処理はいらない）
     *   しきい値（face.threshold）やモデルを変えたときも、キーが変わるので計算し直しになる
     *   使われなくなった古いキーは、CACHE_DAYS 日で期限切れになる
     *
     * @param  Builder<Student>  $students  判定する生徒（生徒の ID だけを select したクエリ）
     * @return array<int, string>
     */
    public function levels(Builder $students): array
    {
        $version = config()->string('face.model_version');
        $threshold = config()->float('face.threshold');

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
        foreach ($stats->chunk(self::CHUNK_SIZE) as $chunk) {
            // 生徒ID => キャッシュのキー（例：face_quality:human-3.3.6-faceres:0.75:12:5:340 … 生徒12・写真5枚・いちばん新しい写真の ID 340）
            /** @var array<int, string> $keys */
            $keys = $chunk->mapWithKeys(static fn (stdClass $row): array => [
                (int) $row->student_id => "face_quality:{$version}:{$threshold}:{$row->student_id}:{$row->photos}:{$row->last_id}",
            ])->all();
            $cached = Cache::many(array_values($keys)); // まとめて読む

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
                ->each(function (Collection $samples, int $studentId) use ($keys, &$levels, &$computed): void {
                    $level = $this->of($samples)['level'];
                    $levels[$studentId] = $level;
                    $computed[$keys[$studentId]] = $level;
                });
            Cache::putMany($computed, now()->addDays(self::CACHE_DAYS)); // まとめて書く
        }

        return $levels;
    }
}
