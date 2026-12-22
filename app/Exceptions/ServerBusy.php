<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * 混み合って処理できなかったエラーを、500 ではなく 503 + Retry-After にする（bootstrap/app.php の withExceptions）
 *   ・データベースのデッドロック・ロック待ちの時間切れ（SQLSTATE 40001 など。Laravel の ConcurrencyErrorDetector で見分ける）
 *     ロック待ちの上限は config/database.php の DB_LOCK_WAIT_TIMEOUT（innodb_lock_wait_timeout）
 *   ・PHP の実行時間の上限（受付のルートは LimitCheckinTime で短くしている）
 *   受付の書き込みは冪等（request_id）なので、少し待って送り直せば正しく記録される。
 *   端末（face-checkin.js）は 503 を送り直し、Retry-After より早くは送らない（同時に送り直しが重ならないように、間隔を空ける）
 *   もとの例外は、ふだんどおりログに残る（ここで変えるのは返事だけ）
 */
final readonly class ServerBusy
{
    public const RETRY_AFTER_SECONDS = 2;

    public const MESSAGE = '混み合っています。少し待ってから、もう一度お試しください。';

    public function __construct(private ConcurrencyErrorDetector $detector) {}

    // 混み合って処理できなかったエラーなら、その 503（ほかのエラーなら null。ふだんどおりの返事にする）
    public function from(Throwable $e): ?ServiceUnavailableHttpException
    {
        if (! $this->detector->causedByConcurrencyError($e) && ! self::timedOut($e)) {
            return null;
        }

        return new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, self::MESSAGE, $e);
    }

    // PHP の実行時間の上限を超えた（Laravel は、止まった処理を FatalError にしてから返事を作る）
    private static function timedOut(Throwable $e): bool
    {
        return $e instanceof FatalError && str_starts_with($e->getMessage(), 'Maximum execution time');
    }
}
