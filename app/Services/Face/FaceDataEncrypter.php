<?php

declare(strict_types=1);

namespace App\Services\Face;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 生体データと入校証の番号（IDm）専用の暗号化（config/face.php の encryption）
 *   顔の特徴量（face_samples・checkin_embeddings）・顔写真のファイル・照合の索引と、そっくりさんの紐づけの控え（キャッシュ）に使う
 *   入校証の IDm（student_cards）にも使う。検索は hmac()（鍵を替えている間は hmacs()）でする（App\Models\StudentCard）
 *   セッション・クッキーの APP_KEY とは別の鍵（FACE_DATA_KEY）にする。APP_KEY が漏れても、生体データは読めない
 *   FACE_DATA_KEY が空のときは、これまでどおり APP_KEY を使う（開発環境・移行する前）
 *
 * 前の鍵（previous keys）
 *   FACE_PREVIOUS_DATA_KEYS（カンマ区切り）に入れた鍵で暗号化したものも読める（書くのはいつも今の鍵）
 *   FACE_DATA_KEY を入れたあとも、face.encryption.accept_app_key が true の間は、APP_KEY（と APP_PREVIOUS_KEYS）で
 *   暗号化したものを読める（移る前に保存した特徴量・写真を読めるように）
 *
 * 鍵を入れる・替える手順
 *   1. php artisan faces:key で新しい鍵を作り、FACE_DATA_KEY に入れる。替えるときは、それまでの鍵を FACE_PREVIOUS_DATA_KEYS に入れる
 *      APP_KEY から移るときは、FACE_ACCEPT_APP_KEY=true にする（既定は false。APP_KEY で暗号化したものは読まない）
 *   2. php artisan faces:reencrypt で、保存済みの特徴量と顔写真を今の鍵で暗号化し直す（授業のない時間に）
 *   3. 終わったら FACE_PREVIOUS_DATA_KEYS を空にし、APP_KEY から移ったときは FACE_ACCEPT_APP_KEY=false にする
 *
 * hmac() … 鍵から作る HMAC（顔写真のフォルダ名・特徴量の指紋）
 *   これまでと同じ値になるように、設定に書いた鍵の文字列（base64:…）をそのまま HMAC の鍵にする
 *   （FACE_DATA_KEY が空なら APP_KEY の文字列。以前 FaceImageStore・ReplayGuard が APP_KEY から作っていた値と同じ）
 * hmacs() … 今の鍵と前の鍵の、それぞれの HMAC（保存してある HMAC で探すとき。前の鍵で入れた行も、入れ直すまで見つかるように）
 */
final class FaceDataEncrypter extends Encrypter
{
    /**
     * @param  string  $key  今の鍵（base64 を戻したバイト列）
     * @param  list<string>  $previousKeys  前の鍵（読むときだけ使う。base64 を戻したバイト列）
     * @param  string  $hmacKey  HMAC の鍵（設定に書いた鍵の文字列のまま）
     * @param  list<string>  $previousHmacKeys  前の鍵の、HMAC の鍵（探すときだけ使う。設定に書いた鍵の文字列のまま）
     */
    public function __construct(
        string $key,
        string $cipher,
        array $previousKeys,
        #[\SensitiveParameter] private readonly string $hmacKey,
        #[\SensitiveParameter] private readonly array $previousHmacKeys = [],
    ) {
        parent::__construct($key, $cipher);
        $this->previousKeys($previousKeys);
    }

    // config/face.php の encryption と、config/app.php の key・previous_keys・cipher から作る
    public static function fromConfig(): self
    {
        $cipher = config()->string('app.cipher', 'AES-256-CBC');
        $faceKey = trim((string) config('face.encryption.key', ''));
        $appKey = trim((string) config('app.key', ''));
        $appPrevious = self::listOf(config('app.previous_keys', []));

        if ($faceKey === '' && $appKey === '') {
            throw new RuntimeException('生体データの暗号化の鍵がありません。FACE_DATA_KEY（または APP_KEY）を設定してください。');
        }

        $current = $faceKey !== '' ? $faceKey : $appKey;
        $previous = self::listOf(config('face.encryption.previous_keys', []));
        if ($faceKey === '') {
            $previous = [...$previous, ...$appPrevious]; // APP_KEY を使う間は、APP_KEY の前の鍵も読めるように（これまでと同じ）
        } elseif (config()->boolean('face.encryption.accept_app_key', false)) {
            $previous = [...$previous, $appKey, ...$appPrevious]; // APP_KEY から移る間は、APP_KEY で暗号化した分も読めるように
        }

        $previous = array_values(array_unique(array_filter(
            $previous,
            static fn (string $key): bool => $key !== '' && $key !== $current,
        )));

        return new self(
            self::parseKey($current),
            $cipher,
            array_map(self::parseKey(...), $previous),
            $current,
            $previous,
        );
    }

    // 鍵から作る HMAC-SHA256（16進数64文字）
    public function hmac(string $data): string
    {
        return hash_hmac('sha256', $data, $this->hmacKey);
    }

    /** @return non-empty-list<string> 今の鍵の HMAC と、前の鍵の HMAC（保存してある HMAC で探すときに使う） */
    public function hmacs(string $data): array
    {
        return [$this->hmac($data), ...array_map(static fn (string $key): string => hash_hmac('sha256', $data, $key), $this->previousHmacKeys)];
    }

    /**
     * 今の鍵で暗号化し直す（faces:reencrypt が使う）
     *   今の鍵で暗号化してあれば null（書き直さなくてよい）。前の鍵で暗号化してあれば、今の鍵で暗号化した値
     *
     * @throws DecryptException 今の鍵でも前の鍵でも読めない
     */
    public function reencryptString(string $payload): ?string
    {
        try {
            (new Encrypter($this->key, $this->cipher))->decryptString($payload);

            return null;
        } catch (DecryptException) {
            return $this->encryptString($this->decryptString($payload));
        }
    }

    // 設定の鍵の文字列（base64:… か、そのままの文字列）を、暗号化に使うバイト列にする（Laravel の APP_KEY と同じ書き方）
    private static function parseKey(string $key): string
    {
        return Str::startsWith($key, 'base64:') ? (string) base64_decode(Str::after($key, 'base64:'), true) : $key;
    }

    /** @return list<string> */
    private static function listOf(mixed $value): array
    {
        $items = is_string($value) ? explode(',', $value) : (array) $value;

        return array_values(array_filter(array_map(
            static fn (mixed $item): string => is_string($item) ? trim($item) : '',
            $items,
        ), static fn (string $item): bool => $item !== ''));
    }
}
