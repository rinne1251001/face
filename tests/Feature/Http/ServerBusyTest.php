<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Exceptions\ServerBusy;
use App\Http\Middleware\LimitCheckinTime;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as ViewInstance;
use PDOException;
use RuntimeException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * 混み合って処理できなかったエラー（App\Exceptions\ServerBusy）と、受付の実行時間の上限（App\Http\Middleware\LimitCheckinTime）
 *   デッドロック・ロック待ちの時間切れ・実行時間の上限は、500 ではなく 503 + Retry-After（端末は少し待って送り直す）
 */
class ServerBusyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // 503 の画面のレイアウトの @vite（ビルドしたファイルがなくても画面を出せるように）
    }

    public function test_deadlock_is_returned_as_503_with_retry_after(): void
    {
        Route::post('/_test/deadlock', static fn () => throw self::queryException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));

        $this->postJson('/_test/deadlock')
            ->assertStatus(503)
            ->assertHeader('Retry-After', (string) ServerBusy::RETRY_AFTER_SECONDS)
            ->assertJsonPath('message', ServerBusy::MESSAGE);
    }

    // 画面（JSON でないリクエスト）なら、503 の画面（resources/views/errors/503.blade.php）
    //   画面の文は変えてよいように、ここでは「503 の画面が出たか」だけを確かめる
    public function test_lock_wait_timeout_on_a_page_is_returned_as_503_page(): void
    {
        Route::get('/_test/lock-wait', static fn () => throw self::queryException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));

        // 503 の画面（errors/503.blade.php）を使ったか。画面の文やタイトルは変えてよいので、ビューの名前で確かめる
        $rendered = [];
        View::composer('*', static function (ViewInstance $view) use (&$rendered): void {
            $rendered[] = $view->name();
        });

        $this->get('/_test/lock-wait')
            ->assertStatus(503)
            ->assertHeader('Retry-After', (string) ServerBusy::RETRY_AFTER_SECONDS);
        $this->assertContains('errors::503', $rendered);
    }

    // ほかのエラーは、ふだんどおり 500
    public function test_other_errors_stay_500(): void
    {
        Route::post('/_test/broken', static fn () => throw new RuntimeException('壊れた'));

        $this->postJson('/_test/broken')->assertStatus(500)->assertHeaderMissing('Retry-After');
    }

    // 実行時間の上限を超えた（Laravel は止まった処理を FatalError にする）
    public function test_execution_time_limit_is_busy(): void
    {
        $busy = app(ServerBusy::class);

        $timedOut = new FatalError('Maximum execution time of 10 seconds exceeded', 0, ['type' => E_ERROR, 'message' => 'Maximum execution time of 10 seconds exceeded', 'file' => __FILE__, 'line' => __LINE__]);
        $this->assertSame(503, $busy->from($timedOut)?->getStatusCode());
        $this->assertNull($busy->from(new FatalError('Allowed memory size exhausted', 0, ['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => __FILE__, 'line' => __LINE__])));
        $this->assertNull($busy->from(new RuntimeException('壊れた')));
    }

    // 受付の POST だけ、実行時間の上限を短くする。返事を作ったら、もとの上限に戻す
    public function test_checkin_time_limit_is_applied_only_while_handling_and_restored(): void
    {
        config(['school.checkin.time_limit_seconds' => 7]);
        $before = ini_get('max_execution_time');

        $during = null;
        (new LimitCheckinTime)->handle(Request::create('/'), static function () use (&$during): Response {
            $during = ini_get('max_execution_time');

            return new Response;
        });

        $this->assertSame('7', $during);
        $this->assertSame($before, ini_get('max_execution_time'));

        foreach (['camera.checkin.challenges', 'camera.checkin.card', 'camera.checkin.store', 'teacher.checkin.challenges', 'teacher.checkin.card', 'teacher.checkin.store'] as $name) {
            $this->assertContains(LimitCheckinTime::class, Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [], $name);
        }
    }

    private static function queryException(string $message): QueryException
    {
        $pdo = new PDOException($message);

        return new QueryException('mariadb', 'insert into attendances (student_id) values (?)', [1], $pdo);
    }
}
