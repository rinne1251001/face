<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Face\FaceLookalikes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 顔が似ている生徒どうしの紐づけを、全員分計算し直す（face_lookalikes）
 *   ふだんは、写真が変わった生徒の分だけが自動で計算し直される（FaceLookalikes::refreshIfStale()）。
 *   はじめて入れたとき・照合のモデルを替えたとき・config/face.php の lookalike.similarity を変えたときに実行する
 *   全校1,000人で数秒、2,000人で30秒ほどかかる
 *   最後に、そっくりさんがいる生徒の数と、いちばん多い生徒の人数を出す
 *   （多すぎると照合の候補が増えて受付が遅くなるので、lookalike.similarity を上げる。ただし threshold より下にする）
 *
 * --if-stale … 照合の索引の版が変わっているときだけ計算する（必要なら全員分）。routes/console.php が10分ごとに動かす
 *   受付の通信のあとでは、授業の時間帯は計算せず、全員分も計算しない（FaceLookalikes::refreshAfterCheckin()）ので、
 *   授業の時間帯に写真を変えたときや、キャッシュを消した直後などに全員分が必要になったときは、ここで計算する
 */
final class RebuildFaceLookalikes extends Command
{
    protected $signature = 'faces:lookalikes {--if-stale : 照合の索引の版が変わっているときだけ計算する}';

    protected $description = '顔が似ている生徒どうしの紐づけを、全員分計算し直す';

    public function handle(FaceLookalikes $lookalikes): int
    {
        $started = microtime(true);

        if ($this->option('if-stale')) {
            $this->info($lookalikes->refreshIfStale()
                ? sprintf('紐づけを計算し直しました（%.1f 秒）。', microtime(true) - $started)
                : '紐づけは最新です（またはほかの処理が計算中です）。');

            return self::SUCCESS;
        }

        $pairs = $lookalikes->rebuildAll();
        $this->info(sprintf('%d 組を紐づけました（%.1f 秒）。', $pairs, microtime(true) - $started));

        $counts = DB::table('face_lookalikes')
            ->select('student_id', DB::raw('count(*) as lookalikes'))
            ->groupBy('student_id')
            ->pluck('lookalikes')
            ->map(static fn (mixed $count): int => (int) $count);
        if ($counts->isNotEmpty()) {
            $this->line(sprintf(
                'そっくりさんがいる生徒：%d 人（平均 %.1f 人、いちばん多い生徒で %d 人）',
                $counts->count(),
                $counts->avg(),
                $counts->max(),
            ));
        }

        return self::SUCCESS;
    }
}
