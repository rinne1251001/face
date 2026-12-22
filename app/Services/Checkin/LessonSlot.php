<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Subject;
use App\Services\CheckinWindow;

// 受付する授業1コマ分（授業・時限・受付時間・その時限の教室）
final readonly class LessonSlot
{
    /**
     * 次の4つは ClassroomLessons::forDay()・in()（教室のカメラ）のときだけ入る。教室のカメラが「この生徒はこの教室の受講者か」を確かめるのに使う
     *
     * @param  list<int>  $roomIds  この時限の教室（クラスごとに違う教室をすべて）
     * @param  list<int|null>  $roomClassIds  この教室でこの時限を受けるクラスの ID（クラスの受講生がいない授業は [null]）
     * @param  bool  $unassignedHere  クラスのある授業で、クラス未定の受講生がこの教室で受けるか
     * @param  array<int, int>  $studentRooms  生徒ごとに教室を選んでいる受講生（生徒ID => 教室ID。ほかの教室を選んだ生徒も入る）
     */
    public function __construct(
        public Subject $subject,
        public int $period,
        public CheckinWindow $window,
        public array $roomIds = [],
        public array $roomClassIds = [],
        public bool $unassignedHere = false,
        public array $studentRooms = [],
    ) {}
}
