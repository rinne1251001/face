<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Services\ClassroomLessons;
use App\Services\TimetableVersion;
use App\Support\LockedCache;
use Carbon\CarbonImmutable;

// 教室ごとの「その日の授業」のキャッシュ
//   全校の教室の分を1つにまとめて、1日に1回作る（ClassroomLessons::forDay()）。どの教室のカメラも、同じキャッシュを読む
//     （教室ごとに分けると、朝いちばんや時間割を変えた直後に、教室の数だけ同じ計算をすることになる）
//   保存するのは ID と表示に使う値だけ（モデルは入れない）。受付時間（CheckinWindow）は日付と時限から作り直せる
//   キーに時間割と名簿の版（TimetableVersion::withRoster()）を入れるので、時間割・生徒のクラス・受講する授業を変えたら、すぐに作り直される
//   作り直すのは、1つのリクエストだけ（LockedCache。受付中に時間割を保存しても、何回も作り直さない）
//   room_class_ids  … この教室でその時限を受けるクラス（クラスの受講生がいない授業は [null]）
//   unassigned_here … クラスのある授業で、クラス未定の受講生がこの教室で受けるか
//   教室のカメラは、この2つで「この生徒はこの教室の受講者か」を確かめる（attendsHere()。生徒の授業を全部読み直さない）
final readonly class ClassroomLessonCache
{
    // キャッシュの中身の形を変えたら上げる（古い形のキャッシュを読まないように、キーに入れる）
    private const FORMAT = 5; // 5 … 教室ごとに分けていたのを、全校の分を1つにまとめた

    public function __construct(
        private LockedCache $cache,
        private ClassroomLessons $lessons,
        private TimetableVersion $timetable,
        private int $ttlSeconds,
    ) {}

    /** @return list<array{subject_id: int, subject_name: string, period: int, room_class_ids: list<int|null>, unassigned_here: bool}> */
    public function forClassroom(int $classroomId, CarbonImmutable $date): array
    {
        return $this->forDay($date->startOfDay())[$classroomId] ?? [];
    }

    /** @return array<int, list<array{subject_id: int, subject_name: string, period: int, room_class_ids: list<int|null>, unassigned_here: bool}>> 教室ID => 授業 */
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
            ], $slots),
            $this->lessons->forDay($day),
        ));
    }

    /**
     * その授業の受講生が、このクラス（null はクラス未定）なら、この教室で受けるか
     *
     * @param  array{room_class_ids: list<int|null>, unassigned_here?: bool}  $lesson
     */
    public static function attendsHere(array $lesson, ?int $classId): bool
    {
        if (in_array($classId, $lesson['room_class_ids'], true)) {
            return true;
        }

        return $classId === null && ($lesson['unassigned_here'] ?? false);
    }
}
