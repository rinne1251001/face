<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Subject;
use App\Services\CheckinWindow;

// 受付する授業1コマ分（授業・時限・受付時間・その時限の教室）
final readonly class LessonSlot
{
    /**
     * @param  list<int>  $roomIds  この時限の教室（ClassroomLessons::forStudent() では、その生徒のクラスの教室）
     * @param  list<int|null>  $roomClassIds  この教室でこの時限を受けるクラスの ID（null はクラス未定の生徒）。
     *                                        ClassroomLessons::in() のときだけ入る（教室のカメラが「受講者か」を確かめるのに使う）
     */
    public function __construct(
        public Subject $subject,
        public int $period,
        public CheckinWindow $window,
        public array $roomIds = [],
        public array $roomClassIds = [],
    ) {}
}