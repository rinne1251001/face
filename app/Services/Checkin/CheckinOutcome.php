<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Attendance;
use App\Models\Student;

// 1回の受付で、どの授業を記録したか（RecordAttendance が作り、CheckinResponse が画面への返事にする）
final readonly class CheckinOutcome
{
    /**
     * @param  list<array{slot: LessonSlot, attendance: Attendance}>  $recorded  今回の受付で記録したもの（同じ request_id の再送を含む）
     * @param  list<array{slot: LessonSlot, attendance: Attendance}>  $existing  別の受付や手動で、先に記録済みだったもの
     * @param  list<LessonSlot>  $revised  この受付の記録を先生が手動で変えた・消していたので、記録し直さなかった授業
     */
    public function __construct(
        public Student $student,
        public array $recorded,
        public array $existing,
        public array $revised = [],
    ) {}

    public function result(): CheckinResult
    {
        return match (true) {
            $this->recorded !== [] => CheckinResult::Recorded,
            $this->revised !== [] => CheckinResult::Revised,
            $this->existing !== [] => CheckinResult::Already,
            default => CheckinResult::Closed,
        };
    }
}
