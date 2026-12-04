<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Subject;
use App\Services\CheckinWindow;

// 受付する授業1コマ分（授業・時限・受付時間・その時限の教室）
final readonly class LessonSlot
{
    /** @param list<int> $roomIds */
    public function __construct(
        public Subject $subject,
        public int $period,
        public CheckinWindow $window,
        public array $roomIds = [],
    ) {}
}