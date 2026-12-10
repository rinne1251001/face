<?php

declare(strict_types=1);

namespace App\Services\Face;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 顔写真のファイル（storage/app/private の下。config/face.php の images）
 *   ・JPEG かを確かめてから、GD で読み直して書き出す（EXIF の撮影場所・機種などのメタデータは、ここで落ちる）
 *   ・中身は APP_KEY で暗号化してから置く（特徴量と同じく、ディスクやバックアップだけが漏れても見られない）
 *   ・フォルダ名は、生徒ID を APP_KEY で鍵をかけたハッシュにする（パスから、だれの写真かが分からない）
 *     APP_KEY を変えたあとも、保存済みの写真は face_samples.image_path のパスで読める
 *   ・暗号化する前に置いた写真（.jpg）も、そのまま読める（faces:encrypt-images で暗号化し直せる）
 */
final readonly class FaceImageStore
{
    private const EXTENSION = '.enc';

    public function __construct(
        private Filesystem $disk,
        private Encrypter $encrypter,
        private string $directory,
        private string $dirKey,
        private int $maxPixels,
        private int $jpegQuality,
    ) {}

    // 生徒ごとのフォルダ（例：faces/3f9a…（32文字））
    public function directoryFor(int $studentId): string
    {
        return $this->directory.'/'.substr(hash_hmac('sha256', "face-dir:{$studentId}", $this->dirKey), 0, 32);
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
        if ($info === false || $info[2] !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > $this->maxPixels) {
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

    // 保存した写真（JPEG）を読む。ない・復号できないときは null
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

    // 生徒の写真のフォルダを消す（生徒を削除したとき。古い形のフォルダも）
    public function deleteStudent(int $studentId): void
    {
        $this->disk->deleteDirectory($this->directoryFor($studentId));
        $this->disk->deleteDirectory($this->legacyDirectoryFor($studentId));
    }
}