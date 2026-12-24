<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// withoutOverlapping() の数字は、同じコマンドが重ならないようにするロックを残す時間（分）
//   停電や強制終了で途中で止まると、ロックを外せずに残る。書かないと 24 時間（1440分）残り、
//   10分ごとのコマンドは1日動かず、1日1回のコマンドは次の日の分まで動かないことがあるので、短くしておく
//   ふだんかかる時間より長くする（1日1回のものは、はじめて動かすときや、たまった分を消すときに時間がかかるので 6 時間）

// 年度が終わって、卒業・退学した生徒を停止し、続けない教師の「ログイン可」を外す（年度更新で決めておいた日になった人だけ。ApplyYearEnd）
//   cron がない環境では、ふつうのリクエストをきっかけにした1日1回の処理（App\Jobs\PruneExpiredRecords）が、同じことをする
Schedule::command('roster:year-end')->dailyAt('03:00')->withoutOverlapping(6 * 60);

// 保持期間を過ぎた記録を消す（照合ログ・タッチの記録・顔写真・使い捨ての値・送られた特徴量。各モデルの prunable()）
//   cron で schedule:run を動かせる環境だけで動く。動かせない環境では、ふつうのリクエストをきっかけに消す
//   （config/school.php の retention.prune。ここで消し終えた日は、リクエストからは消さない）
Schedule::command('records:prune')->dailyAt('03:10')->withoutOverlapping(6 * 60);

// 照合ログを、日ごとに集計する（昨日の分。顔写真の一覧の成功率・そっくり一覧の件数。MatchLogStats）
//   cron がない環境でも、古い記録を消すときと、一覧を開いたときに進む
Schedule::command('match-logs:aggregate')->dailyAt('00:30')->withoutOverlapping(6 * 60);

// 終わった年度の、生徒ごとの月別の出席率などを数えておく（生徒の分析の「推移が似ている卒業生・退学生」。PastYearTrends）
//   数えるのは、まだ数えていない年度と、過去の出席を変えた年度だけ（ふだんは年に1回）
//   cron がない環境では、1日1回の処理（App\Jobs\PruneExpiredRecords）が、少しずつ進める
Schedule::command('attendance:past-trends')->dailyAt('01:00')->withoutOverlapping(6 * 60);

// 顔が似ている生徒どうしの紐づけを、必要なときだけ計算し直す（照合の索引の版が変わっていて、まだ計算していないとき）
//   受付の通信のあとでは、授業の時間帯は計算せず、それ以外の時間も変わった生徒の分しか計算しない
//   （FaceLookalikes::refreshAfterCheckin()）。授業の時間帯に写真を変えたときや、キャッシュを消した直後などに
//   全員分が必要になったときは、ここで計算する（cron で schedule:run を動かせる環境だけ）
Schedule::command('faces:lookalikes --if-stale')->everyTenMinutes()->withoutOverlapping(30);
