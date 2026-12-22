<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Subject;
use App\Services\CheckinWindow;
use App\Services\LessonRoster;
use Carbon\CarbonImmutable;

/**
 * 教室のカメラの受付で、「この教室で、いま受付時間の授業を、この教室で受ける生徒」を求める
 *   1. この教室のその日の授業（ClassroomLessonCache）のうち、$at に受付時間のもの
 *   2. その授業のその時限を受ける生徒（LessonRoster::takersOn()。先生の受付・出席一覧と同じ判定）
 *   3. そのうち、この教室で受ける生徒（ClassroomLessonCache::attendsHere()。生徒ごとに選んだ教室 → なければクラスごと・クラス未定の生徒の教室）
 *   受付のたびに受講生の SQL を出さない（1 と 2 はキャッシュ。授業のモデルを読む SQL 1回だけ）
 *   以前は Camera\MatchController::attendees() にあった処理（受講の判定を LessonRoster にまとめるため、ここに移した）
 */
final readonly class ClassroomAttendees
{
    public function __construct(
        private ClassroomLessonCache $roomLessons,
        private LessonRoster $roster,
    ) {}

    public function at(int $classroomId, CarbonImmutable $at): RoomAttendees
    {
        $today = $at->startOfDay();
        $open = array_values(array_filter(
            $this->roomLessons->forClassroom($classroomId, $today),
            static fn (array $lesson): bool => CheckinWindow::for($today, $lesson['period'])->isOpenAt($at),
        ));
        if ($open === []) {
            return RoomAttendees::none($classroomId, $today);
        }

        $subjects = Subject::query()
            ->whereKey(array_values(array_unique(array_column($open, 'subject_id'))))
            ->get()
            ->keyBy(static fn (Subject $subject): int => $subject->id);

        $students = [];
        foreach ($open as $i => $lesson) {
            $subject = $subjects->get($lesson['subject_id']);
            if ($subject === null) {
                continue; // キャッシュを作ったあとに削除された授業
            }
            foreach ($this->roster->takersOn($subject, $today, $lesson['period']) as $studentId => $classId) {
                if (ClassroomLessonCache::attendsHere($lesson, $classroomId, $studentId, $classId)) {
                    $students[$studentId][] = $i;
                }
            }
        }
        ksort($students);

        return new RoomAttendees($classroomId, $today, $open, $subjects, $students);
    }
}
