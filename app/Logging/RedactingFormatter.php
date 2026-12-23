<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * 決めた書き方（JSON など。.env の LOG_STDERR_FORMATTER）のまま書き、最後に個人を特定できる値を伏せる（SensitiveText）
 *   ふつうの1行の書き方には、スタックトレースも出す RedactingLineFormatter を使う
 */
final readonly class RedactingFormatter implements FormatterInterface
{
    public function __construct(private FormatterInterface $inner) {}

    public function format(LogRecord $record): mixed
    {
        return SensitiveText::redactAll($this->inner->format($record));
    }

    /** @param  array<LogRecord>  $records */
    public function formatBatch(array $records): mixed
    {
        return SensitiveText::redactAll($this->inner->formatBatch($records));
    }
}
