<?php

declare(strict_types=1);

namespace App\Enums;

// 年度の途中の休学・退学の種類（student_leaves.type に入る値）
enum StudentLeaveType: string
{
    case Leave = 'leave';
    case Withdrawal = 'withdrawal';

    public function label(): string
    {
        return match ($this) {
            self::Leave => '休学',
            self::Withdrawal => '退学',
        };
    }
}
