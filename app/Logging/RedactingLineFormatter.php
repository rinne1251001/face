<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

/**
 * Laravel のふだんのログの書き方（LineFormatter。スタックトレースつき）で書き、最後に個人を特定できる値を伏せる（SensitiveText）
 *   メッセージ・文脈（context）・例外のメッセージ・スタックトレースの引数のどこに入っていても伏せられるよう、
 *   1行にまとめた「書く直前の文」に対して伏せる（processor では、例外のスタックトレースまでは届かないため）
 */
final class RedactingLineFormatter extends LineFormatter
{
    private const DATE_FORMAT = 'Y-m-d H:i:s'; // Laravel の LogManager と同じ

    public function __construct()
    {
        // Laravel の LogManager::formatter() と同じ設定（改行をそのまま・空の文脈を出さない・スタックトレースを出す）
        parent::__construct(null, self::DATE_FORMAT, true, true, true);
    }

    public function format(LogRecord $record): string
    {
        return SensitiveText::redact(parent::format($record));
    }
}
