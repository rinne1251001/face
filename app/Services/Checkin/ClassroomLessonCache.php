<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Services\ClassroomLessons;
use App\Services\StudentRooms;
use App\Services\TimetableVersion;
use App\Support\LockedCache;
use Carbon\CarbonImmutable;

// 教室ごとの「その日の授業」のキャッシュ
//   全校の教室の分を1つにまとめて、1日に1回作る（ClassroomLessons::forDay()）。どの教室のカメラも、同じキャッシュを読む
//     （教室ごとに分けると、朝いちばんや時間割を変えた直後に、教室の数だけ同じ計算をすることになる）
//   保存するのは ID と表示に使う値だけ（モデルは入れない）。受付時間（CheckinWindow）は日付と時限から作り直せる
//   キーに時間割と名簿の版（TimetableVersion::withRoster()）を入れるので、時間割・生徒のクラス・受講する授業・生徒ごとの教室を変えたら、すぐに作り直される
//   作り直すのは、1つのリクエストだけ（LockedCache。受付中に時間割を保存しても、何回も作り直さない）
//   room_class_ids  … この教室でその時限を受けるクラス（クラスの受講生がいない授業は [null]）
//   unassigned_here … クラスのある授業で、クラス未定の受講生がこの教室で受けるか
//   student_rooms   … 生徒ごとに教室を選んでいる受講生（生徒ID => 教室ID。ほかの教室を選んだ生徒も入る）
//   教室のカメラは、この3つで「この生徒はこの教室の受講者か」を確かめる（attendsHere()。生徒の授業を全部読み直さない）
/** @phpstan-type RoomLesson array{subject_id: int, subject_name: string, period: int, room_class_ids: list<int|null>, unassigned_here: bool, student_rooms: array<int, int>} */
final readonly class ClassroomLessonCache
{
    // キャッシュの中身の形を変えたら上げる（古い形のキャッシュを読まないように、キーに入れる）
    private const FORMAT = 7; // 7 … その日に受けている受講生だけで求める（受講の期間。TakingPeriod）

    public function __construct(
        private LockedCache $cache,
        private ClassroomLessons $lessons,
        private TimetableVersion $timetable,
        private int $ttlSeconds,
    ) {}

    /** @return list<RoomLesson> */
    public function forClassroom(int $classroomId, CarbonImmutable $date): array
    {
        return $this->forDay($date->startOfDay())[$classroomId] ?? [];
    }

    /** @return array<int, list<RoomLesson>> 教室ID => 授業 */
    private function forDay(CarbonImmutable $day): array
    {
        $key = sprintf('room_lessons:f%d:%s:v%s', self::FORMAT, $day->toDateString(), $this->timetable->withRoster());

        return $this->cache->remember($key, $this->ttlSeconds, fn (): array => array_map(
            static fn (array $slots): array => array_map(static fn (LessonSlot $slot): array => [
                'subject_id' => $slot->subject->id,
                'subject_name' => $slot->subject->name,
                'period' => $slot->period,
                'room_class_ids' => $slot->roomClassIds,
                'unassigned_here' => $slot->unassignedHere,
                'student_rooms' => $slot->studentRooms,
            ], $slots),
            $this->lessons->forDay($day),
        ));
    }

    /**
     * その授業の受講生（$classId は授業の年度のクラス。null はクラス未定）が、この教室で受けるか
     *   教室を選んでいる生徒は、その教室だけ。選んでいなければ、クラスの教室（決め方は、生徒のカレンダーと同じ StudentRooms::roomsFor()）
     *
     * @param  RoomLesson  $lesson  forClassroom($classroomId) の行
     */
    public static function attendsHere(array $lesson, int $classroomId, int $studentId, ?int $classId): bool
    {
        $classAttendsHere = in_array($classId, $lesson['room_class_ids'], true) || ($classId === null && $lesson['unassigned_here']);
        $rooms = StudentRooms::roomsFor($lesson['student_rooms'][$studentId] ?? null, $classAttendsHere ? [$classroomId] : []);

        return in_array($classroomId, $rooms, true);
    }
}
