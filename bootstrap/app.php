<?php

use App\Http\Middleware\TriggerRecordPruning;
use App\Http\Middleware\UseCameraSessionCookie;
use App\Support\OldInput;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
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
    )
    ->withMiddleware(function (Middleware $middleware) use ($area): void {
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
    })->create();