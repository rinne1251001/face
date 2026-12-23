<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;

/**
 * 「代わりのログ」（emergency）でも、個人を特定できる値を伏せる LogManager（AppServiceProvider で、Laravel のものと入れ替える）
 *   代わりのログ … チャンネルを作れなかったとき（.env の LOG_CHANNEL・LOG_STACK・LOG_LEVEL の間違い、送り先や PHP の拡張がないなど）に、
 *                   Laravel が storage/logs/laravel.log に直接書くもの
 *   Laravel は代わりのログに config/logging.php の tap を付けないので、ここで付ける
 *   （設定が間違っているときに使うログなので、伏せるかどうかは設定で変えられるようにしない）
 *   final にしない（テストの Log::spy() が、このクラスを継承して差し替えるため）
 */
class RedactingLogManager extends LogManager
{
    protected function createEmergencyLogger(): LoggerInterface
    {
        $logger = parent::createEmergencyLogger();
        if ($logger instanceof Logger) {
            (new RedactSensitiveData)($logger);
        }

        return $logger;
    }
}
