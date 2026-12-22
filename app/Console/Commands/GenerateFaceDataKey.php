<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;

/**
 * 生体データ用の鍵（FACE_DATA_KEY）を作って表示する（.env には書かない。書き方は表示のとおり）
 *   鍵の形は APP_KEY と同じ（base64:…。暗号の方式は config/app.php の cipher）
 *   入れたあとの手順は faces:reencrypt（App\Console\Commands\ReencryptFaceData）を参照
 */
final class GenerateFaceDataKey extends Command
{
    protected $signature = 'faces:key';

    protected $description = '生体データ用の暗号化の鍵（FACE_DATA_KEY）を作って表示する';

    public function handle(): int
    {
        $key = 'base64:'.base64_encode(Encrypter::generateKey(config()->string('app.cipher', 'AES-256-CBC')));

        $this->line("FACE_DATA_KEY={$key}");
        $this->newLine();
        $this->line('すでに FACE_DATA_KEY を使っているときは、それまでの鍵を FACE_PREVIOUS_DATA_KEYS に移してから入れ替え、');
        $this->line('php artisan faces:reencrypt で暗号化し直してください。');

        return self::SUCCESS;
    }
}
