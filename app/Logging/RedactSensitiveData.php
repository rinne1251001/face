<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Logger as Monolog;

/**
 * ログのチャンネルの tap（config/logging.php の 'tap'）
 *   ファイルに書くチャンネルの書き方を、個人を特定できる値を伏せるもの（RedactingLineFormatter）に替える
 *   stack のチャンネルは、中のチャンネル（daily など）の書き方をそのまま使うので、中のチャンネルに付ける
 */
final class RedactSensitiveData
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! $monolog instanceof Monolog) {
            return;
        }

        foreach ($monolog->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter(new RedactingLineFormatter);
            }
        }
    }
}
