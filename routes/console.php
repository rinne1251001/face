<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 保持期間を過ぎた照合ログ・タッチの記録を消す（MatchLog・CardRead の prunable()）
Schedule::command('model:prune')->dailyAt('03:10');