<?php

declare(strict_types=1);

namespace App\Actions\Attendance;

use App\Enums\AttendanceStatus;
use Carbon\CarbonImmutable;

/**
 * 表の1つのセルの変更
 *   status   … 変えたあとの出欠
 *   expected … 画面に出ていた、変える前の出欠。いまの記録がこれと違えば、反映しない（ApplyManualChanges）
 */
final readonly class ManualChange
{
    public function __construct(
        public int $studentId,
        public int $subjectId,
        public int $period,
        public ?AttendanceStatus $status,   // null = 未記録に戻す
        public ?AttendanceStatus $expected, // null = 未記録と出ていた
    ) {}

    /** @return array{student_id: int, subject_id: int, date: string, period: int} */
    public function keys(CarbonImmutable $date): array
    {
        return [
            'student_id' => $this->studentId,
            'subject_id' => $this->subjectId,
            'date' => $date->toDateString(),
            'period' => $this->period,
        ];
    }

    /** @return array{int, int, int} ロックを取る順番 */
    public function lockOrder(): array
    {
        return [$this->studentId, $this->subjectId, $this->period];
    }
}
