<?php

declare(strict_types=1);

namespace App\Casts;

use App\Services\Face\FaceDataEncrypter;
use Illuminate\Container\Container;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * 顔の特徴量を「float32 を連結したバイナリを、生体データ用の鍵で暗号化した文字列」として保存する（読むときは list<float> に戻す）
 *   ・鍵は APP_KEY ではなく FACE_DATA_KEY（FaceDataEncrypter。空なら APP_KEY）。APP_KEY が漏れても特徴量は読めない
 *   ・DB のバックアップや SQL の結果だけが漏れても、鍵がなければ特徴量は読めない
 *   ・前の鍵（FACE_PREVIOUS_DATA_KEYS）で暗号化したものも読める。今の鍵で暗号化し直すのは faces:reencrypt
 *   ・JSON のまま（1枚 約21KB）より小さく（約7KB）、読むのも速い
 *   ・特徴量はもともと float32（ブラウザの Float32Array）なので、精度は落ちない
 * 読むたびに復号するので、同じ行で何度も使うときは、いったん変数に入れてから使う
 *
 * @implements CastsAttributes<list<float>|null, mixed>
 */
final class EncryptedVector implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return list<float>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $vector = unpack('g*', self::encrypter()->decryptString((string) $value));
        if ($vector === false) {
            throw new InvalidArgumentException("{$key} を読み取れませんでした。");
        }

        return array_values($vector);
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("{$key} は数値の配列にしてください。");
        }

        return self::encrypter()->encryptString(pack('g*', ...array_map(floatval(...), $value)));
    }

    // キャストは Eloquent が作るので、コンストラクタで受け取れない。コンテナから取る（AppServiceProvider の scoped）
    private static function encrypter(): FaceDataEncrypter
    {
        return Container::getInstance()->make(FaceDataEncrypter::class);
    }
}
