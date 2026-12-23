<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Logging\RedactingLineFormatter;
use App\Logging\SensitiveText;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use RuntimeException;
use Tests\TestCase;

/**
 * ログに個人を特定できる値を残さない（App\Logging。config/logging.php の tap・config/database.php の mask_bindings_in_exception_messages）
 */
class RedactSensitiveDataTest extends TestCase
{
    use RefreshDatabase;

    // IDm（16桁の16進数）は、メッセージ・文脈・例外のメッセージのどこに入っていても伏せる
    public function test_idm_is_redacted_everywhere_in_a_log_line(): void
    {
        $line = (new RedactingLineFormatter)->format(new LogRecord(
            new \DateTimeImmutable,
            'testing',
            Level::Error,
            '入校証 0123456789ABCDEF の読み取りに失敗',
            [
                'idm' => '0123456789abcdef',
                'exception' => new RuntimeException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '山田 太郎' for key 'students_name_unique'"),
            ],
        ));

        $this->assertStringNotContainsStringIgnoringCase('0123456789ABCDEF', $line);
        $this->assertStringContainsString('入校証 '.SensitiveText::IDM_MASK.' の読み取り', $line);
        $this->assertStringNotContainsString('山田 太郎', $line);
        $this->assertStringContainsString("Duplicate entry '".SensitiveText::VALUE_MASK."' for key", $line);
    }

    // スタックトレースの引数は15文字で切られる（'0123456789ABCDE...'）ので、15桁も伏せる。長いハッシュ・UUID は伏せない
    public function test_truncated_idm_is_redacted_but_hashes_are_kept(): void
    {
        $hash = hash('sha256', 'x');
        $uuid = '0f8fad5b-d9cb-469f-a165-70867728950e';

        $this->assertSame(
            "#0 handle('".SensitiveText::IDM_MASK."...') {$hash} {$uuid} 1734567890123",
            SensitiveText::redact("#0 handle('0123456789ABCDE...') {$hash} {$uuid} 1734567890123"),
        );
    }

    // ファイルに書くチャンネルは、伏せる書き方になっている（stack は中のチャンネルの書き方を使う）
    public function test_file_channels_use_the_redacting_formatter(): void
    {
        foreach (['single', 'daily', 'checkin', 'csp'] as $channel) {
            $monolog = Log::channel($channel)->getLogger();
            $this->assertInstanceOf(Logger::class, $monolog);
            foreach ($monolog->getHandlers() as $handler) {
                $this->assertInstanceOf(FormattableHandlerInterface::class, $handler);
                $this->assertInstanceOf(RedactingLineFormatter::class, $handler->getFormatter(), $channel);
            }
        }
    }

    // ログの出し先を変えても（標準エラー出力・syslog・errorlog・papertrail）、伏せる書き方になっている
    public function test_other_channels_also_use_the_redacting_formatter(): void
    {
        // papertrail は、送り先と sockets 拡張がないと作れない（作れないと、Laravel は代わりのログに書く）
        //   sockets のない環境（Windows の PHP の初期設定など）では、送る部分だけを差し替えて、チャンネルの設定（tap）を確かめる
        config(['logging.channels.papertrail.handler_with' => ['host' => '127.0.0.1', 'port' => 514]]);
        if (! extension_loaded('sockets')) {
            config([
                'logging.channels.papertrail.handler' => StreamHandler::class,
                'logging.channels.papertrail.handler_with' => ['stream' => 'php://memory'],
            ]);
        }
        foreach (['stderr', 'syslog', 'errorlog', 'papertrail', 'monthly'] as $channel) {
            $monolog = Log::channel($channel)->getLogger();
            $this->assertInstanceOf(Logger::class, $monolog);
            $this->assertNotSame([], $monolog->getHandlers(), $channel);
            foreach ($monolog->getHandlers() as $handler) {
                $this->assertInstanceOf(FormattableHandlerInterface::class, $handler);
                $this->assertInstanceOf(RedactingLineFormatter::class, $handler->getFormatter(), $channel);
            }
        }
    }

    // チャンネルを作れなかったとき（設定の間違いなど）に Laravel が使う、代わりのログでも伏せる
    public function test_emergency_logger_is_redacted(): void
    {
        config([
            'logging.channels.emergency.path' => 'php://memory',
            'logging.channels.broken' => ['driver' => 'single', 'path' => 'php://memory', 'level' => 'no-such-level'],
        ]);

        // チャンネルがない・ログのレベルの間違い・stack の中のチャンネルを作れない
        foreach ([Log::channel('no-such-channel'), Log::channel('broken'), Log::stack(['broken'])] as $logger) {
            $this->assertInstanceOf(\Illuminate\Log\Logger::class, $logger);
            $logger->error('入校証 0123456789ABCDEF', $this->record()->context);

            $monolog = $logger->getLogger();
            $this->assertInstanceOf(Logger::class, $monolog);
            $handler = $monolog->getHandlers()[0];
            $this->assertInstanceOf(StreamHandler::class, $handler);
            $stream = $handler->getStream();
            $this->assertIsResource($stream);
            $written = (string) stream_get_contents($stream, -1, 0);

            $this->assertStringContainsString('Unable to create configured logger', $written); // 代わりのログに書かれた
            $this->assertStringContainsString('入校証 '.SensitiveText::IDM_MASK, $written);
            $this->assertStringNotContainsStringIgnoringCase('0123456789ABCDEF', $written);
            $this->assertStringNotContainsString('山田 太郎', $written);
        }
    }

    // 標準エラー出力を JSON で書く設定（LOG_STDERR_FORMATTER）でも、JSON のまま伏せる
    public function test_json_formatter_is_kept_and_redacted(): void
    {
        config(['logging.channels.stderr.formatter' => JsonFormatter::class]);
        $monolog = Log::channel('stderr')->getLogger();
        $this->assertInstanceOf(Logger::class, $monolog);
        $handler = $monolog->getHandlers()[0];
        $this->assertInstanceOf(FormattableHandlerInterface::class, $handler);

        $line = $handler->getFormatter()->format($this->record());
        $this->assertIsString($line);
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['入校証 '.SensitiveText::IDM_MASK, SensitiveText::IDM_MASK], [$data['message'], $data['context']['idm']]);
        $this->assertStringNotContainsStringIgnoringCase('0123456789ABCDEF', $line);
    }

    // Slack は、書き方を通さずにメッセージと文脈を送るので、送る前に伏せる
    public function test_slack_payload_is_redacted(): void
    {
        config(['logging.channels.slack.url' => 'https://hooks.example.test/x']);
        $monolog = Log::channel('slack')->getLogger();
        $this->assertInstanceOf(Logger::class, $monolog);
        $handler = $monolog->getHandlers()[0];
        $this->assertInstanceOf(SlackWebhookHandler::class, $handler);

        $record = ($handler->popProcessor())($this->record());
        $payload = json_encode($handler->getSlackRecord()->getSlackData($record), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsStringIgnoringCase('0123456789ABCDEF', $payload);
        $this->assertStringNotContainsString('山田 太郎', $payload);
        $this->assertStringContainsString('入校証 '.SensitiveText::IDM_MASK, $payload);
    }

    private function record(): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable, 'testing', Level::Critical, '入校証 0123456789ABCDEF', [
            'idm' => '0123456789abcdef',
            'exception' => new RuntimeException("Duplicate entry '山田 太郎' for key 'students_name_unique'"),
        ]);
    }

    // SQL の値（氏名・IDm など）は、例外のメッセージに入れない（? のまま）
    public function test_query_exception_message_does_not_contain_bindings(): void
    {
        try {
            DB::table('students')->insert(['name' => '山田 太郎', 'no_such_column' => '0123456789ABCDEF']);
            $this->fail('例外になるはず');
        } catch (QueryException $e) {
            $this->assertStringNotContainsString('山田 太郎', $e->getMessage());
            $this->assertStringNotContainsString('0123456789ABCDEF', $e->getMessage());
            $this->assertStringContainsString('?', $e->getMessage());
        }
    }
}
