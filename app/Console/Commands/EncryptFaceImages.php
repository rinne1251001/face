<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FaceSample;
use App\Services\Face\FaceImageStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 暗号化する前に保存した顔写真（faces/{生徒ID}/….jpg）を、暗号化して推測できないフォルダに置き直す（FaceImageStore）
 *   1枚ずつ：新しいファイルを書く → 行のパスを書き換える → 確定したら古いファイルを消す
 *   途中で止まっても、もう一度動かせば残りを続ける（何回動かしてもよい）
 *   使い方：php artisan faces:encrypt-images（--dry-run で、件数だけ数える）
 */
final class EncryptFaceImages extends Command
{
    protected $signature = 'faces:encrypt-images {--dry-run : 置き直さずに、件数だけ数える}';

    protected $description = '暗号化する前に保存した顔写真を、暗号化して置き直す';

    public function handle(FaceImageStore $images): int
    {
        $query = FaceSample::query()->whereNotNull('image_path')->select(['id', 'student_id', 'image_path']);
        $done = 0;
        $missing = 0;

        $query->lazyById(200)->each(function (FaceSample $sample) use ($images, &$done, &$missing): void {
            $path = (string) $sample->image_path;
            if ($images->isEncrypted($path)) {
                return;
            }
            if ($this->option('dry-run')) {
                $done++;

                return;
            }

            $jpeg = $images->exists($path) ? $images->get($path) : null;
            if ($jpeg === null) {
                $missing++;

                return;
            }

            $newPath = $images->put($sample->student_id, $jpeg);
            try {
                DB::transaction(function () use ($sample, $newPath, $path, $images): void {
                    $sample->forceFill(['image_path' => $newPath])->saveQuietly(); // 照合の版は上げない（特徴量は変わらない）
                    DB::afterCommit(static fn () => $images->delete($path));
                });
            } catch (\Throwable $e) {
                $images->delete($newPath);
                throw $e;
            }
            $done++;
        });

        $this->info($this->option('dry-run')
            ? "暗号化されていない顔写真：{$done}枚"
            : "暗号化して置き直した顔写真：{$done}枚（ファイルが見つからなかったもの：{$missing}枚）");

        return self::SUCCESS;
    }
}
