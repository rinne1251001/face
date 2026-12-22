<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Logging\RedactingLineFormatter;
use App\Logging\SensitiveText;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\FormattableHandlerInterface;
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
