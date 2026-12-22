<?php

declare(strict_types=1);

namespace App\Services;

/**
 * 出席率の集計（AttendanceStats）の1件：「1人 × 1授業 × 月 × 曜日 × 時限」ごとにまとめた、状態ごとのコマ数
 *   1コマずつ（1人 × 1授業 × 1日 × 1時限）持つと、受講生の多い授業では年度の後半に何十万件にもなるので、
 *   画面で使う単位（生徒・授業・月・曜日・時限、今日の分）にまとめて数えておく。
 *   記録がないコマ（受付が終わっていて、顔認証をしなかった生徒）は、AttendanceStats が absent に数える
 *   今日のコマは別の1件にし、date に今日の日付を入れる（一覧の「今日の出欠」に使う。ほかの日の分は null）
 *   プロパティ名は Collection の where('student_id', …)・groupBy('month')・sum('present') などで使うので、
 *   列の名前（スネークケース）のままにする
 */
final readonly class AttendanceRecord
{
    /**
     * @param  string|null  $date  今日の分なら今日の日付（例：2026-10-05）。ほかの日の分は null
     * @param  string  $month  月（例：2026-10）。月ごとの出席率に使う
     * @param  int  $weekday  曜日（1 = 月 … 7 = 日）
     * @param  int  $present  出席のコマ数
     * @param  int  $late  遅刻のコマ数
     * @param  int  $excused  公欠のコマ数
     * @param  int  $absent  欠席のコマ数（記録がなく、欠席として数えたコマを含む）
     */
    public function __construct(
        public int $student_id,
        public int $subject_id,
        public ?string $date,
        public string $month,
        public int $weekday,
        public int $period,
        public int $present = 0,
        public int $late = 0,
        public int $excused = 0,
        public int $absent = 0,
    ) {}
}
