<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Services\ClassroomLessons;
use App\Services\TimetableVersion;
use App\Support\LockedCache;
use Carbon\CarbonImmutable;

// 教室ごとの「その日の授業」のキャッシュ（ClassroomLessons::in() は、年度の全授業と受講生を読むので重い）
//   保存するのは ID と表示に使う値だけ（モデルは入れない）。受付時間（CheckinWindow）は日付と時限から作り直せる
//   キーに時間割の版（TimetableVersion）を入れるので、時間割を変えたら、すぐに作り直される
//   版を上げない変更（生徒のクラス替え・教室の削除など）は、config/school.php の cache.room_lessons_ttl_seconds 秒たてば反映される
//   作り直すのは、同じ教室について1つのリクエストだけ（LockedCache。受付中に時間割を保存しても、同じ教室で何回も作り直さない）
//   room_class_ids … この教室でその時限を受けるクラス（null はクラス未定の生徒）。
//                    教室のカメラが「この生徒はこの教室の受講者か」を、生徒の授業を全部読まずに確かめるのに使う
final readonly class ClassroomLessonCache
{
    // キャッシュの中身の形を変えたら上げる（古い形のキャッシュを読まないように、キーに入れる）
    private const FORMAT = 2;

    public function __construct(
        private LockedCache $cache,
        private ClassroomLessons $lessons,
        private TimetableVersion $timetable,
        private int $ttlSeconds,
    ) {}

    /** @return list<array{subject_id: int, subject_name: string, period: int, room_class_ids: list<int|null>}> */
    public function forClassroom(int $classroomId, CarbonImmutable $date): array
    {
        $day = $date->startOfDay();
        $key = sprintf('room_lessons:f%d:%s:v%d:%d', self::FORMAT, $day->toDateString(), $this->timetable->current(), $classroomId);

        return $this->cache->remember($key, $this->ttlSeconds, fn (): array => array_map(
            static fn (LessonSlot $slot): array => [
                'subject_id' => $slot->subject->id,
                'subject_name' => $slot->subject->name,
                'period' => $slot->period,
                'room_class_ids' => $slot->roomClassIds,
            ],
            $this->lessons->in($classroomId, $day),
        ));
    }
}