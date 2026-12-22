<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Subject;
use App\Services\CheckinWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * ある教室で、ある時刻に受付時間の授業と、それをこの教室で受ける生徒（ClassroomAttendees::at() が作る）
 *   lessons  … 受付時間の授業（ClassroomLessonCache の行）
 *   students … 生徒ID => この教室で受ける授業（lessons の添字。受付時間が重なると2つ以上）
 *
 * @phpstan-import-type RoomLesson from ClassroomLessonCache
 */
final readonly class RoomAttendees
{
    /**
     * @param  list<RoomLesson>  $lessons
     * @param  Collection<int, Subject>  $subjects  授業ID => 授業（lessons の授業）
     * @param  array<int, list<int>>  $students
     */
    public function __construct(
        public int $classroomId,
        public CarbonImmutable $date,
        public array $lessons,
        private Collection $subjects,
        public array $students,
    ) {}

    // 受付時間の授業がない（または、受ける生徒がいない）
    public static function none(int $classroomId, CarbonImmutable $date): self
    {
        return new self($classroomId, $date, [], new Collection, []);
    }

    // この教室で受ける生徒（照合の候補の元）
    /** @return list<int> */
    public function studentIds(): array
    {
        return array_keys($this->students);
    }

    // この生徒は、この教室で受付時間の授業のどれかを受けるか
    public function has(int $studentId): bool
    {
        return isset($this->students[$studentId]);
    }

    // この生徒がこの教室で受ける、受付時間の授業（受けないなら空）
    /** @return list<LessonSlot> */
    public function slotsFor(int $studentId): array
    {
        $slots = [];
        foreach (array_values(array_unique($this->students[$studentId] ?? [])) as $i) {
            $lesson = $this->lessons[$i];
            $subject = $this->subjects->get($lesson['subject_id']);
            if ($subject === null) {
                continue; // キャッシュを作ったあとに削除された授業
            }
            $slots[] = new LessonSlot(
                $subject,
                $lesson['period'],
                CheckinWindow::for($this->date, $lesson['period']),
                [$this->classroomId],
                $lesson['room_class_ids'],
                $lesson['unassigned_here'],
                $lesson['student_rooms'],
            );
        }

        return $slots;
    }
}
