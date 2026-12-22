<?php

declare(strict_types=1);

namespace App\Services\Face;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToRetrieveMetadata;

/**
 * 顔写真のファイル（storage/app/private の下。config/face.php の images）
 *   ・JPEG かを確かめてから、GD で読み直して書き出す（EXIF の撮影場所・機種などのメタデータは、ここで落ちる）
 *   ・中身は生体データ用の鍵（FACE_DATA_KEY。FaceDataEncrypter）で暗号化してから置く
 *     （ディスクやバックアップだけが漏れても見られない。APP_KEY が漏れても見られない）
 *   ・フォルダ名は、生徒ID を生体データ用の鍵で HMAC にした値にする（パスから、だれの写真かが分からない）
 *     鍵を替えたあとも、保存済みの写真は face_samples.image_path のパスで読める（前の鍵は FACE_PREVIOUS_DATA_KEYS）
 *   ・暗号化する前に置いた写真（.jpg）も、そのまま読める（faces:encrypt-images で暗号化し直せる）
 *   ・鍵を替えたあとは、faces:reencrypt で今の鍵で暗号化し直す（reencrypt()）
 */
final readonly class FaceImageStore
{
    private const EXTENSION = '.enc';

    public function __construct(
        private Filesystem $disk,
        private FaceDataEncrypter $encrypter,
        private string $directory,
        private int $maxPixels,
        private int $jpegQuality,
    ) {}

    // 生徒ごとのフォルダ（例：faces/3f9a…（32文字））
    public function directoryFor(int $studentId): string
    {
        return $this->directory.'/'.substr($this->encrypter->hmac("face-dir:{$studentId}"), 0, 32);
    }

    // 暗号化する前の、生徒ID のままのフォルダ（古い写真を消すときに使う）
    public function legacyDirectoryFor(int $studentId): string
    {
        return "{$this->directory}/{$studentId}";
    }

    /**
     * Data URL（data:image/jpeg;base64,…）を、メタデータを落とした JPEG にする（保存はしない）
     * JPEG でない・大きすぎる・読めないときは ValidationException（$field のエラーにする）
     */
    public function sanitizeDataUrl(string $dataUrl, string $field): string
    {
        $prefix = 'data:image/jpeg;base64,';
        $binary = str_starts_with($dataUrl, $prefix) ? base64_decode(substr($dataUrl, strlen($prefix)), true) : false;
        $fail = static fn (): ValidationException => ValidationException::withMessages([$field => '画像データが正しくありません。']);
        if ($binary === false || $binary === '') {
            throw $fail();
        }

        // 中身が JPEG か（拡張子や Data URL の書き方ではなく、ファイルの先頭から調べる）・大きすぎないか
        $info = @getimagesizefromstring($binary);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1 || $this->maxPixels < $info[0] * $info[1]) {
            throw $fail();
        }

        // 読み直して書き出す（画素だけが残り、EXIF などのメタデータは残らない）
        $image = @imagecreatefromstring($binary);
        if ($image === false) {
            throw $fail();
        }
        try {
            ob_start();
            $ok = imagejpeg($image, null, $this->jpegQuality);
            $jpeg = (string) ob_get_clean();
        } finally {
            imagedestroy($image);
        }
        if (! $ok || $jpeg === '') {
            throw $fail();
        }

        return $jpeg;
    }

    // 暗号化して保存し、保存したパスを返す
    public function put(int $studentId, string $jpeg): string
    {
        $path = $this->directoryFor($studentId).'/'.Str::uuid().self::EXTENSION;
        if (! $this->disk->put($path, $this->encrypter->encryptString($jpeg))) {
            throw new \RuntimeException('顔写真を保存できませんでした。');
        }

        return $path;
    }

    // 保存した写真（JPEG）を読む。ない・復号できないときは null（前の鍵で暗号化した写真も読める）
    public function get(string $path): ?string
    {
        $stored = $this->disk->get($path);
        if ($stored === null) {
            return null;
        }
        if (! str_ends_with($path, self::EXTENSION)) {
            return $stored; // 暗号化する前に置いた写真
        }
        try {
            return $this->encrypter->decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * 前の鍵で暗号化した写真か（faces:reencrypt --dry-run で数えるとき）
     *
     * @throws DecryptException 今の鍵でも前の鍵でも読めない
     */
    public function needsReencrypt(string $path): bool
    {
        if (! $this->isEncrypted($path)) {
            return false;
        }
        $stored = $this->disk->get($path);

        return $stored !== null && $this->encrypter->reencryptString($stored) !== null;
    }

    /**
     * 暗号化した写真を、今の鍵で暗号化し直す（faces:reencrypt）。同じパスのまま置き換える
     *   別の名前に書いてから入れ替えるので、途中で止まっても、元のファイルが半分だけ書き換わることはない
     *
     * @return bool 書き直したら true（今の鍵で暗号化済み・暗号化していない写真・ファイルがないときは false）
     *
     * @throws DecryptException 今の鍵でも前の鍵でも読めない
     */
    public function reencrypt(string $path): bool
    {
        if (! $this->isEncrypted($path)) {
            return false;
        }
        $stored = $this->disk->get($path);
        if ($stored === null) {
            return false;
        }

        $reencrypted = $this->encrypter->reencryptString($stored);
        if ($reencrypted === null) {
            return false;
        }

        $temporary = $path.'.tmp';
        if (! $this->disk->put($temporary, $reencrypted) || ! $this->disk->move($temporary, $path)) {
            $this->disk->delete($temporary);
            throw new \RuntimeException("顔写真を暗号化し直せませんでした：{$path}");
        }

        return true;
    }

    public function exists(string $path): bool
    {
        return $this->disk->exists($path);
    }

    // 暗号化されているか（faces:encrypt-images が、暗号化し直す写真を探すのに使う）
    public function isEncrypted(string $path): bool
    {
        return str_ends_with($path, self::EXTENSION);
    }

    /** @param  string|list<string>  $paths */
    public function delete(string|array $paths): void
    {
        $paths = array_values(array_filter((array) $paths, static fn (string $path): bool => $path !== ''));
        if ($paths !== []) {
            $this->disk->delete($paths);
        }
    }

    /**
     * 置いてある顔写真のファイル（暗号化した写真・暗号化する前の写真・書きかけの .tmp）。ほかのファイル（.gitignore など）は入れない
     *
     * @return list<string> face_samples.image_path と同じ形のパス
     */
    public function paths(): array
    {
        return array_values(array_filter(
            $this->disk->allFiles($this->directory),
            static fn (string $path): bool => preg_match('/\.(enc|jpe?g|tmp)$/i', $path) === 1,
        ));
    }

    // ファイルを最後に書いた時刻（UNIX 時刻。もうなければ null）
    public function modifiedAt(string $path): ?int
    {
        try {
            return $this->disk->lastModified($path);
        } catch (UnableToRetrieveMetadata) {
            return null; // 調べている間に消えた
        }
    }

    // 生徒の写真のフォルダを消す（生徒を削除したとき。古い形のフォルダも）
    public function deleteStudent(int $studentId): void
    {
        $this->disk->deleteDirectory($this->directoryFor($studentId));
        $this->disk->deleteDirectory($this->legacyDirectoryFor($studentId));
    }
}
