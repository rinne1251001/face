<?php

declare(strict_types=1);

namespace App\Services\Face;

use Illuminate\Container\Container;
use Illuminate\Validation\ValidationException;

/**
 * 顔の特徴量（ベクトル）の形を確かめて、長さ1にそろえる
 *   明るい部屋では数値が大きく、暗い部屋では小さくなるので、長さを1にそろえてから比べる
 *   長さ1どうしなら、内積（かけ算の合計）がそのままコサイン類似度（2つのベクトルの向きの近さ）になる
 */
final class FaceVector
{
    /**
     * 受け取った配列を確かめ、長さ1に正規化した float の配列を返す
     * $raw は画面から届いたままの値なので mixed で受け取り、ここで形を確かめる
     *
     * @param  string  $field  エラーのときに、どの入力のエラーとして返すか（例：samples.0.embedding）
     * @param  EmbeddingShape|null  $shape  受け付ける次元数（渡さなければコンテナから取る。config/face.php の min_dimension・max_dimension）
     * @return list<float>
     *
     * @throws ValidationException 配列でない・次元数が範囲外・数値以外が入っている・長さが0か無限大
     */
    public static function normalize(mixed $raw, string $field = 'embedding', ?EmbeddingShape $shape = null): array
    {
        $shape ??= Container::getInstance()->make(EmbeddingShape::class);

        // 配列でない、連想配列（リスト形式でない）、次元数（要素数）が設定の範囲の外なら終了
        if (! is_array($raw) || ! array_is_list($raw) || ! $shape->allows(count($raw))) {
            throw ValidationException::withMessages([$field => '特徴量の形式が正しくありません。']);
        }

        // すべての要素の二乗和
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

        // 長さで割って、長さ1にする（例：[3, 4] → [0.6, 0.8]）
        $norm = sqrt($sum);

        return array_map(static fn (int|float $x): float => $x / $norm, $raw);
    }

    /**
     * 2つのベクトルの内積（どちらも長さ1なら、そのままコサイン類似度）
     * 次元が違う（モデル違い）なら -1（一致させない）
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function dot(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            return -1.0;
        }
        $sum = 0.0;
        foreach ($a as $i => $x) {
            $sum += $x * $b[$i];
        }

        return $sum;
    }
}