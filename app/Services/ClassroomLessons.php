<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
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
// 授業1つ分は配列で表す：['subject' => 授業, 'period' => 時限, 'window' => 受付時間]
class ClassroomLessons
{
    // ある日に、ある教室で行う授業（時限の順）
    /** @return list<array{subject: Subject, period: int, window: CheckinWindow}> */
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
                $classIds = $subject->classIdsOn($date, $period) ?: [null];
                $roomIds = array_merge(...array_map(
                    fn (?int $classId) => $this->roomIds($subject, $date, $period, $classId, $homerooms),
                    $classIds,
                ));
                if (in_array($classroomId, $roomIds, true)) {
                    $lessons[] = ['subject' => $subject, 'period' => $period, 'window' => CheckinWindow::for($date, $period)];
                }
            }
        }

        usort($lessons, fn (array $a, array $b) => $a['period'] <=> $b['period']);

        return $lessons;
    }

    // ある日の、ある生徒の授業と、その教室（時限の順）
    //   クラスの授業変更で、この時限にこの授業を受けないクラスの生徒なら、その時限は入れない
    /** @return list<array{subject: Subject, period: int, window: CheckinWindow, room_ids: list<int>}> */
    public function forStudent(Student $student, CarbonInterface $date): array
    {
        $year = AcademicYear::containing($date);
        if ($year === null) {
            return [];
        }

        $classId = $student->enrollments()->where('academic_year_id', $year->id)->value('school_class_id');
        $classId = $classId === null ? null : (int) $classId;

        $subjects = $student->subjects()
            ->where('academic_year_id', $year->id)
            ->with(['schedules.rooms', 'academicYear'])
            ->get()
            ->filter(fn (Subject $subject) => $subject->plannedPeriodsOn($date) !== []
                || $subject->lessonChangesOn($date)->contains('to_subject_id', $subject->id))
            ->load('students.enrollments');

        $homerooms = $this->homerooms($year);
        $lessons = [];
        foreach ($subjects as $subject) {
            foreach ($subject->periodsOn($date) as $period) {
                // 先生の受付（Teacher\CheckinController の notEnrolledMessage）と同じ判定
                // クラスが未定の生徒は止めない
                $classIds = $subject->classIdsOn($date, $period);
                if ($classIds !== [] && $classId !== null && ! in_array($classId, $classIds, true)) {
                    continue;
                }

                $lessons[] = [
                    'subject' => $subject,
                    'period' => $period,
                    'window' => CheckinWindow::for($date, $period),
                    'room_ids' => $this->roomIds($subject, $date, $period, $classId, $homerooms),
                ];
            }
        }

        usort($lessons, fn (array $a, array $b) => $a['period'] <=> $b['period']);

        return $lessons;
    }

    // ある授業の、ある日・ある時限の、あるクラスの教室（いちばん上の 1〜4 の順で探す）
    //   $classId が null … クラスが未定の生徒。クラスを選ばない行、なければ授業のどれかの行の教室
    /**
     * @param  Collection<int, int|null>  $homerooms  クラスID => ホームルームの教室ID
     * @return list<int>
     */
    private function roomIds(Subject $subject, CarbonInterface $date, int $period, ?int $classId, Collection $homerooms): array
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

    // その年度のクラスの、ホームルームの教室（クラスID => 教室ID。未設定なら null）
    /** @return Collection<int, int|null> */
    private function homerooms(AcademicYear $year): Collection
    {
        return SchoolClass::where('academic_year_id', $year->id)->pluck('classroom_id', 'id');
    }
}