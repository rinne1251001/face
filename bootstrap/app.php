<?php

use App\Exceptions\AlreadyRegistered;
use App\Exceptions\ServerBusy;
use App\Http\Controllers\Security\CspReportController;
use App\Http\Middleware\RequireRemoteTicket;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TriggerRecordPruning;
use App\Http\Middleware\UseCameraSessionCookie;
use App\Services\Checkin\RemoteTicket;
use App\Support\OldInput;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

// URL がどの画面か（/admin … 管理者、/camera … カメラ、それ以外 … 教師）
$area = fn (Request $request) => match (true) {
    $request->is('admin', 'admin/*') => 'admin',
    $request->is('camera', 'camera/*') => 'camera',
    default => 'teacher',
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // CSP の違反の知らせ（ブラウザが送る。だれでも送れるので、セッション・CSRF を使わない web の外のルートにする）
        then: function (): void {
            Route::post('csp-report', CspReportController::class)
                ->middleware('throttle:csp-report')
                ->name('csp.report');
        },
    )
    ->withMiddleware(function (Middleware $middleware) use ($area): void {
        // セキュリティのためのレスポンスヘッダー（CSP・埋め込みの禁止・カメラと USB の使用・HSTS など。config/security.php）
        //   web グループではなく全体に入れる（ルートがない URL の 404 や、/up の返事にも付けるため）
        $middleware->append(SecurityHeaders::class);
        // 出席URLの整理券は、nginx でも確かめるので、暗号化しない（署名が付いているので、書き換えられない。個人の情報も入っていない。RemoteTicket）
        $middleware->encryptCookies(except: [RemoteTicket::COOKIE]);
        // 出席URLの送信は、セッションのトークンの代わりに、整理券（SameSite=Lax のクッキー）で確かめる（RequireRemoteTicket）
        //   セッションを始めるより前に確かめて、整理券のない送信で、セッションのファイルを増やさないようにする
        $middleware->preventRequestForgery(except: ['remote/*']);
        $middleware->prependToPriorityList(before: StartSession::class, prepend: RequireRemoteTicket::class);
        // カメラの画面（/camera/...）だけ、別のセッションのクッキーにする（セッションを始めるより前に動かす）
        $middleware->prependToGroup('web', UseCameraSessionCookie::class);
        // ふつうのリクエストをきっかけに、保持期間を過ぎた記録を1日1回消す（cron がなくても消せるように）
        $middleware->appendToGroup('web', TriggerRecordPruning::class);

        $middleware->redirectTo(
            // ログインしていない人が auth: のついたページを開いたときの行き先（その画面のログイン画面）
            guests: fn (Request $request) => route($area($request).'.login'),
            // ログイン済みの人がログイン画面（guest: のついたページ）を開いたときの行き先
            users: fn (Request $request) => match ($area($request)) {
                'admin' => route('admin.students.index'),
                'camera' => route('camera.match'),
                default => route('teacher.dashboard'),
            },
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // 入力エラーで前の画面に戻す（Laravel の標準と同じ動き）。ただし「前回の入力」から、
        // 文字や数字の欄に送られた配列は除く（画面の {{ old('name') }} が 500 エラーにならないように。くわしくは OldInput）
        // JSON で返すときや、戻り先の画面を自分で決めているとき（$e->response）は、null を返して標準の処理に任せる
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($e->response !== null || $request->is('api/*') || $request->expectsJson()) {
                return null;
            }
            $errorBag = $request->input('_error_bag');

            return redirect($e->redirectTo ?? url()->previous())
                ->withInput(OldInput::from($request, $e->validator))
                ->withErrors($e->errors(), is_string($errorBag) ? $errorBag : $e->errorBag);
        });

        // ほぼ同時に同じものが登録されて、一意制約に当たったエラー（管理者・教師の画面のフォーム）は、500 ではなく、入力を残して前の画面に戻す
        //   受付の端末などの JSON の返事は変えない。くわしくは AlreadyRegistered
        $exceptions->render(fn (UniqueConstraintViolationException $e, Request $request) => AlreadyRegistered::response($e, $request));

        // 混み合って処理できなかったエラー（デッドロック・ロック待ちの時間切れ・実行時間の上限）は、500 ではなく 503 + Retry-After
        //   受付の端末は 503 を Retry-After のあとで送り直す（受付の書き込みは request_id で冪等）。くわしくは ServerBusy
        //   返事だけを変える（もとの例外は、ふだんどおりログに残る）。503 の画面は resources/views/errors/503.blade.php
        $exceptions->render(function (Throwable $e, Request $request) use ($exceptions) {
            $busy = app(ServerBusy::class)->from($e);

            return $busy === null ? null : $exceptions->handler->render($request, $busy);
        });
    })->create();
