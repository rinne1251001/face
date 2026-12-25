<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Subject;
use App\Services\SubjectClassMap;
use App\Services\TimetableVersion;
use App\Support\LockedCache;
use Carbon\CarbonInterface;

// 授業ごとの「その日の時限と、時限ごとのクラス」のキャッシュ（先生の受付で、受付のたびに計算しないように）
//   Subject::periodsOn()・classIdsOn() は、受講生全員とその在籍を読むので、受講生の多い授業では重い
//   教室のカメラの ClassroomLessonCache と同じく、キーに時間割と名簿の版（TimetableVersion::withRoster()）を入れるので、
//   時間割・生徒のクラス・受講する授業を変えたら、すぐに作り直される
//   受講生のクラスは SubjectClassMap（SQL 1本）で求める
final readonly class SubjectLessonCache
{
    // キャッシュの中身の形を変えたら上げる
    private const FORMAT = 2; // 2 … その日に受けている受講生のクラスにした（受講の期間。TakingPeriod）

    public function __construct(
        private LockedCache $cache,
        private TimetableVersion $timetable,
        private SubjectClassMap $classMap,
        private int $ttlSeconds,
    ) {}

    // その日の時限の一覧（Subject::periodsOn() と同じ値）
    /** @return list<int> */
    public function periodsOn(Subject $subject, CarbonInterface $date): array
    {
        return $this->dayOf($subject, $date)['periods'];
    }

    // その日・その時限に、この授業を受けるクラス（Subject::classIdsOn() と同じ値）
    /** @return list<int> */
    public function classIdsOn(Subject $subject, CarbonInterface $date, int $period): array
    {
        return $this->dayOf($subject, $date)['class_ids'][$period] ?? [];
    }

    /** @return array{periods: list<int>, class_ids: array<int, list<int>>} */
    private function dayOf(Subject $subject, CarbonInterface $date): array
    {
        $day = $date->toDateString();
        $key = sprintf('subject_lessons:f%d:%s:v%s:%d', self::FORMAT, $day, $this->timetable->withRoster(), $subject->id);

        return $this->cache->remember($key, $this->ttlSeconds, function () use ($subject, $date): array {
            $subject->loadMissing(['academicYear', 'schedules', 'pastSchedules']);
            $this->classMap->apply(collect([$subject]), $date);

            $classIds = [];
            foreach ($subject->plannedPeriodsOn($date) as $period) {
                $classIds[$period] = $subject->classIdsOn($date, $period);
            }
            $periods = $subject->periodsOn($date);
            // 授業変更で「代わりにこの授業をする」時限は、予定の時限に入っていないので、ここで足す
            foreach ($periods as $period) {
                $classIds[$period] ??= $subject->classIdsOn($date, $period);
            }

            return ['periods' => $periods, 'class_ids' => $classIds];
        });
    }
}
