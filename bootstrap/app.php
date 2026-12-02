<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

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
    })->create();
