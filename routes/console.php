<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 保持期間を過ぎた記録を消す（照合ログ・タッチの記録・顔写真・使い捨ての値・送られた特徴量。各モデルの prunable()）
//   cron で schedule:run を動かせる環境だけで動く。動かせない環境では、ふつうのリクエストをきっかけに消す
//   （config/school.php の retention.prune。ここで消し終えた日は、リクエストからは消さない）
Schedule::command('records:prune')->dailyAt('03:10')->withoutOverlapping();