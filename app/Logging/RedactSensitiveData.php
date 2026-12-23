<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\SlackHandler;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Logger as Monolog;

/**
 * ログのチャンネルの tap（config/logging.php の 'tap'）
 *   チャンネルの書き方を、個人を特定できる値を伏せるものに替える（ファイル・標準エラー出力・syslog・Slack など、どのチャンネルにも付ける）
 *     ・ふつうの1行の書き方 … RedactingLineFormatter
 *     ・ほかの書き方（JSON など） … その書き方のまま、書いた文を伏せる（RedactingFormatter）
 *     ・Slack … 書き方を通さずに、メッセージと文脈をそのまま送るので、送る前の中身を伏せる（RedactingProcessor）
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
            if ($handler instanceof SlackWebhookHandler || $handler instanceof SlackHandler) {
                $handler->pushProcessor(new RedactingProcessor);
            } elseif ($handler instanceof FormattableHandlerInterface) {
                $formatter = $handler->getFormatter();
                $handler->setFormatter($formatter::class === LineFormatter::class ? new RedactingLineFormatter : new RedactingFormatter($formatter));
            }
        }
    }
}
