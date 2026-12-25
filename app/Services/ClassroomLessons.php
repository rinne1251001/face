<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\SubjectScheduleRoom;
use App\Services\Checkin\LessonSlot;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

// 教室ごとの「その日の授業」（教室に置いたカメラの出席受付で使う）
//   カメラは教室に置きっぱなしなので、「どの授業の出席を取るか」は、時刻と教室から決める
//
// 授業の教室は、時間割の「教室と担当教師」の行で決まる（クラスごとに教室が違うこともある）
//   1. その日の時間割に、生徒のクラスの行があれば、その教室
//   2. なければ、その日の時間割の「クラスを選ばない行」の教室（クラスが混ざった授業 rooms_by_class = false は、クラスの行がないので、ここから）
//   3. 変則授業・授業変更で、その日の時間割にない時限なら、この授業のほかの曜日の行（1・2と同じ順）
//   4. それもなければ、クラスのホームルームの教室
//
//   生徒ごとに教室を選んでいる受講生（subject_student_rooms）は、上の 1〜4 ではなく、その教室で受ける（決め方は StudentRooms::roomsFor()）
//
// 授業1コマ分は LessonSlot で表す（授業・時限・受付時間・教室）
// 教室のカメラは、この結果を ClassroomLessonCache に入れて使う。受付のたびに生徒の授業を全部読み直すことはしない
//   クラス未定の受講生がどの教室で受けるか（unassignedHere）も、ここで決めておく
class ClassroomLessons
{
    public function __construct(
        private readonly SubjectClassMap $classMap,
        private readonly StudentRooms $studentRooms, // 生徒ごとに選んだ教室
    ) {}

    /**
     * ある日に、ある教室で行う授業（時限の順。中身は forDay() と同じ）
     *
     * @return list<LessonSlot>
     */
    public function in(int $classroomId, CarbonInterface $date): array
    {
        return $this->forDay($date)[$classroomId] ?? [];
    }

    // ある日に、それぞれの教室で行う授業（時限の順）。全校の教室の分を1回で求める
    //   以前は教室ごとに計算していて、教室の数だけ、年度の全授業の受講生を読み直していた
    //   受講生のクラスは SubjectClassMap（SQL 1本）で求める（受講生と在籍のモデルは読み込まない）
    //   LessonSlot に入るもの
    //   roomIds … その時限の教室（クラスごとに違う教室をすべて）
    //   roomClassIds … そのうち、この教室で受けるクラス（クラスの受講生がいない授業は [null]）
    //   unassignedHere … クラスのある授業で、クラス未定の受講生（授業の年度に在籍していて、クラスが決まっていない生徒）がこの教室で受けるか
    //                    授業の年度に在籍していない受講生は、受付の対象にしない（LessonRoster）ので、ここでも数えない
    //                    クラス未定の生徒の教室は「クラスを選ばない行」、なければ授業のどれかの行の教室（roomIds() の $classId が null）
    //                    クラスの授業変更で、この時限にこの授業を受けないクラスがあっても、クラス未定の生徒は止めない
    //                    クラス未定の受講生がいる授業だけ調べる（いなければ false）
    //   studentRooms … 生徒ごとに教室を選んでいる受講生（生徒ID => 教室ID。この時限を受けないクラスの生徒は入れない）
    //                    この生徒たちは、クラスの教室では受けず、選んだ教室だけで受ける（ClassroomLessonCache::attendsHere()）
    //   roomClassIds が空で、unassignedHere か studentRooms だけの授業も入れる（クラス未定・教室を選んだ受講生が、この教室で受けるため。画面の「いまの授業」にも出す）
    /** @return array<int, list<LessonSlot>> 教室ID => 授業（授業がない教室は入れない） */
    public function forDay(CarbonInterface $date): array
    {
        $year = AcademicYear::containing($date);
        if ($year === null) {
            return [];
        }

        // その日に授業がある授業だけにしぼってから、受講生のクラスを調べる
        $subjects = $this->classMap->apply(Subject::where('academic_year_id', $year->id)
            ->with(['schedules.rooms', 'pastSchedules.rooms', 'academicYear'])
            ->orderBy('name')
            ->get()
            ->filter(fn (Subject $subject) => $subject->plannedPeriodsOn($date) !== []
                || $subject->lessonChangesOn($date)->contains('to_subject_id', $subject->id)), $date);
        $subjectIds = array_values($subjects->map(static fn (Subject $subject): int => $subject->id)->all());
        $unassigned = $this->classMap->withUnassigned($subjectIds, $date);
        $chosen = $this->studentRooms->on($date, $subjectIds); // 生徒ごとに教室を選んでいる受講生

        $homerooms = $this->homerooms($year);
        $lessons = [];
        foreach ($subjects as $subject) {
            foreach ($subject->periodsOn($date) as $period) {
                // この時限に受けるクラスの教室を、ぜんぶ集める（クラスの受講生がいない授業は「クラスなし」で探す）
                $roomIds = [];
                $classesIn = []; // 教室ID => その教室で受けるクラス
                $classIds = $subject->classIdsOn($date, $period);
                foreach ($classIds ?: [null] as $classId) {
                    foreach ($this->roomIds($subject, $date, $period, $classId, $homerooms) as $roomId) {
                        $roomIds[] = $roomId;
                        $classesIn[$roomId][] = $classId;
                    }
                }

                // クラスのある授業の、クラス未定の受講生の教室（クラスの受講生がいない授業は、上の [null] で調べ済み）
                $unassignedRooms = $classIds !== [] && isset($unassigned[$subject->id])
                    ? $this->roomIds($subject, $date, $period, null, $homerooms)
                    : [];

                // 生徒ごとに教室を選んでいる受講生の教室（クラスの授業変更で、この時限を受けないクラスの生徒は除く）
                $studentRooms = [];
                foreach ($chosen[$subject->id] ?? [] as $studentId => ['room_id' => $roomId, 'class_id' => $classId]) {
                    if (LessonRoster::classTakes($classId, $classIds)) {
                        $studentRooms[$studentId] = $roomId;
                    }
                }

                $roomIds = array_values(array_unique([...$roomIds, ...$unassignedRooms, ...array_values($studentRooms)]));
                foreach ($roomIds as $roomId) {
                    $lessons[$roomId][] = new LessonSlot(
                        $subject,
                        $period,
                        CheckinWindow::for($date, $period),
                        $roomIds,
                        $classesIn[$roomId] ?? [],
                        in_array($roomId, $unassignedRooms, true),
                        $studentRooms,
                    );
                }
            }
        }

        return array_map(static function (array $slots): array {
            usort($slots, static fn (LessonSlot $a, LessonSlot $b): int => $a->period <=> $b->period);

            return $slots;
        }, $lessons);
    }

    // ある授業の、ある日・ある時限の、あるクラスの教室（いちばん上の 1〜4 の順で探す）
    //   $classId が null … クラスが未定の生徒。クラスを選ばない行、なければ授業のどれかの行の教室
    //   カレンダーの教室名（LessonPlaces）も、同じ決め方で出すので public にしている（schedules.rooms を読み込んでおく）
    /**
     * @param  Collection<int, int|null>  $homerooms  クラスID => ホームルームの教室ID
     * @return list<int>
     */
    public function roomIds(Subject $subject, CarbonInterface $date, int $period, ?int $classId, Collection $homerooms): array
    {
        // その日の時間割（その日の時間割にない時限なら null）
        $schedule = $subject->scheduleOn($date);

        return $this->weeklyRoomIds(
            $subject,
            $schedule !== null && in_array($period, $schedule->periods(), true) ? $schedule : null,
            $classId,
            $homerooms,
        );
    }

    // ある授業の、毎週の時間割のある曜日の、あるクラスの教室（roomIds() の決め方のうち、日付によらないところ）
    //   $schedule が null … 毎週の時間割にない時限（変則授業など）。いちばん上の 3 から探す
    //   授業の詳細の受講生の一覧（LessonPlaces::forTakers()）は、日付ではなく曜日ごとに出すので、これを使う
    /**
     * @param  Collection<int, int|null>  $homerooms  クラスID => ホームルームの教室ID
     * @return list<int>
     */
    public function weeklyRoomIds(Subject $subject, ?SubjectSchedule $schedule, ?int $classId, Collection $homerooms): array
    {
        $todayRows = $schedule === null ? collect() : $schedule->rooms;
        // この授業の、ほかの曜日の行
        $otherRows = $subject->schedules->flatMap(fn ($schedule) => $schedule->rooms);

        $candidates = [
            $classId === null ? collect() : $todayRows->where('school_class_id', $classId),
            $todayRows->whereNull('school_class_id'),
            $classId === null ? collect() : $otherRows->where('school_class_id', $classId),
            $otherRows->whereNull('school_class_id'),
            $classId === null ? $todayRows->merge($otherRows) : collect(),
        ];
        foreach ($candidates as $rows) {
            $ids = [];
            foreach ($rows as $row) {
                if ($row instanceof SubjectScheduleRoom && $row->classroom_id !== null) {
                    $ids[$row->classroom_id] = $row->classroom_id;
                }
            }
            if ($ids !== []) {
                return array_values($ids);
            }
        }

        // 4. クラスのホームルームの教室
        $homeroom = $classId === null ? null : $homerooms->get($classId);

        return $homeroom === null ? [] : [(int) $homeroom];
    }

    // その年度のクラスの、ホームルームの教室（クラスID => 教室ID。未設定なら null）。roomIds() に渡す
    /** @return Collection<int, int|null> */
    public function homerooms(AcademicYear $year): Collection
    {
        /** @var Collection<int, int|null> $homerooms */
        $homerooms = new Collection;
        foreach (SchoolClass::query()->where('academic_year_id', $year->id)->get(['id', 'classroom_id']) as $class) {
            $homerooms->put($class->id, $class->classroom_id);
        }

        return $homerooms;
    }
}
