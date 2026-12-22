<?php

declare(strict_types=1);

use App\Http\Controllers\TestController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| 実験用
|--------------------------------------------------------------------------
*/
// http://127.0.0.1:8000/tests
// ローカル開発環境（APP_ENV=local）でのみ登録される実験用ルート
Route::view('/test', 'tests/test');
Route::view('/toduka', 'tests/toduka');
Route::view('/design1', 'tests/design1');
Route::view('/design2', 'tests/design2');
Route::view('/design3', 'tests/design3');
Route::view('/design4', 'tests/design4');
Route::view('/design5', 'tests/design5');
Route::view('/design6', 'tests/design6');
Route::view('/aaabbbccc', 'tests/aaa');

Route::get('tests', [TestController::class, 'index'])->name('tests.index');

Route::get('/dobon', function () {
    return view('tests.dobon');
});
