<?php

declare(strict_types=1);

namespace App\Enums;

// 年度末の結果（enrollments.result に入る値。年度更新をするまでは null）
enum EnrollmentResult: string
{
    case Promoted = 'promoted';
    case Repeated = 'repeated';
    case Graduated = 'graduated';
    case Withdrawn = 'withdrawn'; // 年度更新の個別調整か、年度の途中の退学（Admin\StudentLeaveController）

    public function label(): string
    {
        return match ($this) {
            self::Promoted => '進級',
            self::Repeated => '留年',
            self::Graduated => '卒業',
            self::Withdrawn => '退学',
        };
    }
}
