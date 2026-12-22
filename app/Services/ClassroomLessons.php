<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Checkin\LessonSlot;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

// 教室ごとの「その日の授業」（教室に置いたカメラの出席受付で使う）
//   カメラは教室に置きっぱなしなので、「どの授業の出席を取るか」は、時刻と教室から決める
//
// 授業の教室は、時間割の「教室と担当教師」の行で決まる（クラスごとに教室が違うこともある）
//   1. その日の時間割に、生徒のクラスの行があれば、その教室
//   2. なければ、その日の時間割の「クラスを選ばない行」の教室
//   3. 変則授業・授業変更で、その日の時間割にない時限なら、この授業のほかの曜日の行（1・2と同じ順）
//   4. それもなければ、クラスのホームルームの教室
//
// 授業1コマ分は LessonSlot で表す（授業・時限・受付時間・教室）
// 教室のカメラは、この結果を ClassroomLessonCache に入れて使う。受付のたびに生徒の授業を全部読み直すことはしない
//   クラス未定の受講生がどの教室で受けるか（unassignedHere）も、ここで決めておく
class ClassroomLessons
{
    // ある日に、ある教室で行う授業（時限の順）
    //   roomIds … その時限の教室（クラスごとに違う教室をすべて）
    //   roomClassIds … そのうち、この教室で受けるクラス（クラスの受講生がいない授業は [null]）
    //   unassignedHere … クラスのある授業で、クラス未定の受講生（授業の年度に在籍していて、クラスが決まっていない生徒）がこの教室で受けるか
    //                    授業の年度に在籍していない受講生は、受付の対象にしない（LessonRoster）ので、ここでも数えない
    //                    クラス未定の生徒の教室は「クラスを選ばない行」、なければ授業のどれかの行の教室（roomIds() の $classId が null）
    //                    クラスの授業変更で、この時限にこの授業を受けないクラスがあっても、クラス未定の生徒は止めない
    //                    クラス未定の受講生がいる授業だけ調べる（いなければ false）
    //   roomClassIds が空で unassignedHere だけの授業も入れる（クラス未定の受講生が、この教室で受けるため。画面の「いまの授業」にも出す）
    /** @return list<LessonSlot> */
    public function in(int $classroomId, CarbonInterface $date): array
    {
        $year = AcademicYear::containing($date);
        if ($year === null) {
            return [];
        }

        // その日に授業がある授業だけにしぼってから、受講生を読み込む（受講生はクラスを調べるのに使う）
        $subjects = Subject::where('academic_year_id', $year->id)
            ->with(['schedules.rooms', 'academicYear'])
            ->orderBy('name')
            ->get()
            ->filter(fn (Subject $subject) => $subject->plannedPeriodsOn($date) !== []
                || $subject->lessonChangesOn($date)->contains('to_subject_id', $subject->id))
            ->load('students.enrollments');

        $homerooms = $this->homerooms($year);
        $lessons = [];
        foreach ($subjects as $subject) {
            foreach ($subject->periodsOn($date) as $period) {
                // この時限に受けるクラスの教室を、ぜんぶ集める（クラスの受講生がいない授業は「クラスなし」で探す）
                $roomIds = [];
                $roomClassIds = []; // この教室で受けるクラス
                $classIds = $subject->classIdsOn($date, $period);
                foreach ($classIds ?: [null] as $classId) {
                    $rooms = $this->roomIds($subject, $date, $period, $classId, $homerooms);
                    $roomIds = array_merge($roomIds, $rooms);
                    if (in_array($classroomId, $rooms, true)) {
                        $roomClassIds[] = $classId;
                    }
                }

                // クラスのある授業の、クラス未定の受講生の教室（クラスの受講生がいない授業は、上の [null] で調べ済み）
                $unassignedHere = false;
                if ($classIds !== [] && $this->hasUnassigned($subject)) {
                    $rooms = $this->roomIds($subject, $date, $period, null, $homerooms);
                    $roomIds = array_merge($roomIds, $rooms);
                    $unassignedHere = in_array($classroomId, $rooms, true);
                }

                if ($roomClassIds !== [] || $unassignedHere) {
                    $lessons[] = new LessonSlot(
                        $subject,
                        $period,
                        CheckinWindow::for($date, $period),
                        array_values(array_unique($roomIds)),
                        $roomClassIds,
                        $unassignedHere,
                    );
                }
            }
        }

        usort($lessons, static fn (LessonSlot $a, LessonSlot $b): int => $a->period <=> $b->period);

        return $lessons;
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
        // その日の時間割の行（その日の時間割にない時限なら空）
        $schedule = $subject->scheduleOn($date);
        $todayRows = $schedule !== null && in_array($period, $schedule->periods(), true)
            ? $schedule->rooms
            : collect();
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
            $ids = array_values($rows->pluck('classroom_id')->filter()->map(fn ($id) => (int) $id)->unique()->all());
            if ($ids !== []) {
                return $ids;
            }
        }

        // 4. クラスのホームルームの教室
        $homeroom = $classId === null ? null : $homerooms->get($classId);

        return $homeroom === null ? [] : [(int) $homeroom];
    }

    // クラス未定の受講生（授業の年度に在籍していて、クラスが決まっていない生徒）がいるか（受講生と在籍は読み込み済み）
    //   授業の年度に在籍していない生徒は、受付の対象にしない（LessonRoster）ので、ここでも数えない
    //   （以前は「在籍がない生徒」をクラス未定としていたため、在籍していてクラスだけ未定の生徒が、カメラの受付で受講者にならなかった）
    private function hasUnassigned(Subject $subject): bool
    {
        return $subject->students->contains(function (Student $student) use ($subject): bool {
            $enrollment = $student->enrollments->firstWhere('academic_year_id', $subject->academic_year_id);

            return $enrollment !== null && $enrollment->school_class_id === null;
        });
    }

    // その年度のクラスの、ホームルームの教室（クラスID => 教室ID。未設定なら null）。roomIds() に渡す
    /** @return Collection<int, int|null> */
    public function homerooms(AcademicYear $year): Collection
    {
        return SchoolClass::where('academic_year_id', $year->id)->pluck('classroom_id', 'id');
    }
}
