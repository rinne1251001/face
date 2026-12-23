<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * ログの中身（メッセージ・文脈）から、書き出す前に、個人を特定できる値を伏せる（SensitiveText）
 *   Slack のように、書き方（formatter）を通さずに、メッセージと文脈をそのまま送るチャンネルで使う（RedactSensitiveData）
 *   例外は、伏せられるように、先に文字（種類・メッセージ・場所）にする
 */
final readonly class RedactingProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: SensitiveText::redact($record->message),
            context: self::values($record->context),
            extra: self::values($record->extra),
        );
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function values(array $values): array
    {
        $redacted = SensitiveText::redactAll((new NormalizerFormatter)->normalizeValue($values));

        return is_array($redacted) ? $redacted : [];
    }
}
