<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\StudentCard;
use App\Services\Face\FaceDataEncrypter;
use App\Services\Face\FaceImageStore;
use App\Services\Face\FaceIndexVersion;
use App\Services\Face\FaceLookalikes;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;

/**
 * 保存済みの生体データと入校証の IDm を、今の鍵（FACE_DATA_KEY）で暗号化し直す（FaceDataEncrypter）
 *   対象：顔写真の特徴量（face_samples.embedding）・受付で送られた特徴量（checkin_embeddings.embedding）・顔写真のファイル
 *         入校証の IDm（student_cards の idm_encrypted と、検索用の idm_hash）
 *   前の鍵（FACE_PREVIOUS_DATA_KEYS、APP_KEY から移るときは APP_KEY）で暗号化したものだけを書き直す（今の鍵のものは飛ばす）
 *   途中で止まっても、もう一度動かせば残りを続ける（何回動かしてもよい）
 *   最後に、照合の索引の版を上げ、そっくりさんの紐づけを計算し直す（キャッシュの控えも、今の鍵で暗号化し直すため）
 *
 * 使い方（授業のない時間に）：
 *   1. php artisan faces:key で鍵を作り、.env の FACE_DATA_KEY に入れる。それまでの鍵は FACE_PREVIOUS_DATA_KEYS へ
 *      （APP_KEY から移るときは、FACE_ACCEPT_APP_KEY=true にする。APP_KEY を FACE_PREVIOUS_DATA_KEYS に書き足さなくてよい。既定は false）
 *   2. php artisan config:cache（設定をキャッシュしているとき）
 *   3. php artisan faces:reencrypt（--dry-run で、書き直す件数だけ数える）
 *   4. 終わったら FACE_PREVIOUS_DATA_KEYS を空にし、APP_KEY から移ったときは FACE_ACCEPT_APP_KEY=false にする
 */
final class ReencryptFaceData extends Command
{
    protected $signature = 'faces:reencrypt {--dry-run : 書き直さずに、件数だけ数える}';

    protected $description = '保存済みの顔の特徴量・顔写真・入校証の IDm を、今の鍵（FACE_DATA_KEY）で暗号化し直す';

    private const CHUNK = 200;

    public function handle(FaceDataEncrypter $encrypter, FaceImageStore $images, FaceIndexVersion $version, FaceLookalikes $lookalikes): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $verb = $dryRun ? '書き直す' : '書き直した';
        $broken = 0;

        foreach (['face_samples', 'checkin_embeddings'] as $table) {
            [$done, $unreadable] = $this->reencryptColumn($encrypter, $table, $dryRun);
            $broken += $unreadable;
            $this->info("{$table}.embedding：{$verb} {$done} 件（読めなかったもの {$unreadable} 件）");
        }

        [$done, $unreadable] = $this->reencryptCards($encrypter, $dryRun);
        $broken += $unreadable;
        $this->info("入校証の IDm：{$verb} {$done} 件（読めなかったもの {$unreadable} 件）");

        [$done, $unreadable] = $this->reencryptImages($images, $dryRun);
        $broken += $unreadable;
        $this->info("顔写真のファイル：{$verb} {$done} 枚（読めなかったもの {$unreadable} 枚）");

        if ($dryRun) {
            return self::SUCCESS;
        }

        // 照合の索引と、そっくりさんの紐づけの控え（キャッシュ）も、今の鍵で作り直す
        $version->bump();
        $lookalikes->rebuildAll();
        $this->info('照合の索引の版を上げ、そっくりさんの紐づけを計算し直しました。');

        if ($broken > 0) {
            $this->warn("読めなかったデータが {$broken} 件あります。FACE_PREVIOUS_DATA_KEYS に前の鍵が入っているか確かめてください。");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * 表の embedding 列を、1行ずつ今の鍵で暗号化し直す（モデルのイベントは動かさない。特徴量の中身は変わらない）
     *
     * @return array{0: int, 1: int} [書き直した（書き直す）件数, 読めなかった件数]
     */
    private function reencryptColumn(FaceDataEncrypter $encrypter, string $table, bool $dryRun): array
    {
        $done = 0;
        $unreadable = 0;

        DB::table($table)
            ->select(['id', 'embedding'])
            ->whereNotNull('embedding')
            ->lazyById(self::CHUNK)
            ->each(function (object $row) use ($encrypter, $table, $dryRun, &$done, &$unreadable): void {
                try {
                    $reencrypted = $encrypter->reencryptString((string) $row->embedding);
                } catch (DecryptException) {
                    $unreadable++;

                    return;
                }
                if ($reencrypted === null) {
                    return; // 今の鍵で暗号化済み
                }
                if (! $dryRun) {
                    DB::table($table)->where('id', $row->id)->update(['embedding' => $reencrypted]);
                }
                $done++;
            });

        return [$done, $unreadable];
    }

    /**
     * 入校証の IDm を、今の鍵で暗号化し直し、検索用の値も今の鍵で作り直す
     *
     * @return array{0: int, 1: int} [書き直した（書き直す）件数, 読めなかった件数]
     */
    private function reencryptCards(FaceDataEncrypter $encrypter, bool $dryRun): array
    {
        $done = 0;
        $unreadable = 0;

        DB::table('student_cards')
            ->select(['id', 'idm_encrypted'])
            ->lazyById(self::CHUNK)
            ->each(function (object $row) use ($encrypter, $dryRun, &$done, &$unreadable): void {
                try {
                    $reencrypted = $encrypter->reencryptString(is_string($row->idm_encrypted) ? $row->idm_encrypted : '');
                } catch (DecryptException) {
                    $unreadable++;

                    return;
                }
                if ($reencrypted === null) {
                    return; // 今の鍵で暗号化済み（検索用の値も、同じときに作っている）
                }
                if (! $dryRun) {
                    DB::table('student_cards')->where('id', $row->id)->update([
                        'idm_encrypted' => $reencrypted,
                        'idm_hash' => StudentCard::hashOf($encrypter->decryptString($reencrypted), $encrypter),
                    ]);
                }
                $done++;
            });

        return [$done, $unreadable];
    }

    /**
     * 暗号化した顔写真のファイルを、今の鍵で暗号化し直す（パスは変えない）
     *   暗号化する前に置いた写真（.jpg）は faces:encrypt-images で置き直す
     *
     * @return array{0: int, 1: int} [書き直した（書き直す）枚数, 読めなかった枚数]
     */
    private function reencryptImages(FaceImageStore $images, bool $dryRun): array
    {
        $done = 0;
        $unreadable = 0;

        DB::table('face_samples')
            ->select(['id', 'image_path'])
            ->whereNotNull('image_path')
            ->lazyById(self::CHUNK)
            ->each(function (object $row) use ($images, $dryRun, &$done, &$unreadable): void {
                $path = (string) $row->image_path;
                if (! $images->isEncrypted($path) || ! $images->exists($path)) {
                    return;
                }
                try {
                    $changed = $dryRun ? $images->needsReencrypt($path) : $images->reencrypt($path);
                } catch (DecryptException) {
                    $unreadable++;

                    return;
                }
                if ($changed) {
                    $done++;
                }
            });

        return [$done, $unreadable];
    }
}
