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
 */
final class RebuildFaceLookalikes extends Command
{
    protected $signature = 'faces:lookalikes';

    protected $description = '顔が似ている生徒どうしの紐づけを、全員分計算し直す';

    public function handle(FaceLookalikes $lookalikes): int
    {
        $started = microtime(true);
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