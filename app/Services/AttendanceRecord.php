<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceStatus;

/**
 * 出席率の集計（AttendanceStats）の1件：1人 × 1授業 × 1日 × 1時限の出欠
 *   記録がないコマは、AttendanceStats が Absent（欠席）として作る
 *   プロパティ名は Collection の where('student_id', …)・groupBy('month')・countBy('status') などで使うので、
 *   列の名前（スネークケース）のままにする（countBy・groupBy は enum を値（'present' など）にして数える）
 */
final readonly class AttendanceRecord
{
    /**
     * @param  string  $date  日付（例：2026-10-05）
     * @param  string  $month  月（例：2026-10）。月ごとの出席率に使う
     * @param  int  $weekday  曜日（1 = 月 … 7 = 日）
     */
    public function __construct(
        public int $student_id,
        public int $subject_id,
        public string $date,
        public string $month,
        public int $weekday,
        public int $period,
        public AttendanceStatus $status,
    ) {}
}