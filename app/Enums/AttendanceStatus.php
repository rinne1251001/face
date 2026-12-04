<?php

declare(strict_types=1);

namespace App\Enums;

// 出席の状態（attendances.status に入る値）
enum AttendanceStatus: string
{
    case Present = 'present';
    case Late = 'late';
    case Excused = 'excused';
    case Absent = 'absent';

    public function label(): string
    {
        return match ($this) {
            self::Present => '出席',
            self::Late => '遅刻',
            self::Excused => '公欠',
            self::Absent => '欠席',
        };
    }

    // 値 => 表示名（例：['present' => '出席', ...]）。前の Attendance::STATUSES の代わり（表の選択肢・入力のチェックに使う）
    /** @return array<string, string> */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::cases() as $case) {
            $labels[$case->value] = $case->label();
        }

        return $labels;
    }
}