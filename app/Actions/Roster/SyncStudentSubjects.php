<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\Subject;
use App\Services\TimetableVersion;
use Illuminate\Support\Facades\DB;

// 生徒の画面（Admin\StudentController の追加・編集）から、受講する授業と、授業ごとの教室を保存する
//   どちらも、その年度の分だけを入れ替える（ほかの年度の受講・教室は残す）
//   外した授業は、行を消さずに、受講の最後の日を入れる（ChangeTaking。それまでの出欠は、表にも集計にも残る）
//   生徒の行・在籍の保存と同じトランザクションの中で呼ぶ（ここではトランザクションを始めない）
//   授業の画面からの保存（受けるクラス・受講生・受講生ごとの教室）は SyncSubjectStudents
final readonly class SyncStudentSubjects
{
    // 受講生ごとの教室（授業・生徒・曜日 => 教室）。生徒の画面の「受講する授業」の教室の列と、授業の画面の「生徒入力」で選ぶ
    private const ROOMS = 'subject_student_rooms';

    public function __construct(
        private TimetableVersion $version,
        private ChangeTaking $taking,
    ) {}

    /**
     * 受講する授業と、授業ごとの教室を、この年度の分だけ入れ替える
     *
     * @param  array<int, int>  $subjectIds  この年度の受講する授業（入力のチェックで、この年度の授業だけにしてある）
     * @param  array<mixed>|null  $rooms  授業ID => 曜日 => 教室ID（「教室」の列がない画面からの保存なら null。教室は変えない）
     */
    public function handle(Student $student, AcademicYear $year, array $subjectIds, ?array $rooms): void
    {
        $this->syncSubjects($student, $year, $subjectIds);

        if ($rooms !== null) {
            $this->saveRooms($student, $year, $subjectIds, $rooms);
        }
    }

    /**
     * 保存してある授業ごとの教室（授業ID => 曜日 => 教室ID）。その年度の授業の分だけ。生徒の画面の「教室」の列の初期値
     *
     * @return array<int, array<int, int>>
     */
    public function savedRooms(Student $student, AcademicYear $year): array
    {
        $rows = DB::table(self::ROOMS)
            ->where('student_id', $student->id)
            ->whereIn('subject_id', $year->subjects()->pluck('id'))
            ->get();

        $rooms = [];
        foreach ($rows as $row) {
            $rooms[(int) $row->subject_id][(int) $row->day_of_week] = (int) $row->classroom_id;
        }

        return $rooms;
    }

    // 受講する授業を、この年度の分だけ入れ替える（ほかの年度の授業は、やめたことにしない）
    /** @param  array<int, int>  $subjectIds */
    private function syncSubjects(Student $student, AcademicYear $year, array $subjectIds): void
    {
        $current = array_values($student->subjects()->where('subjects.academic_year_id', $year->id)->pluck('subjects.id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());
        $this->taking->stop(array_values(array_diff($current, $subjectIds)), [$student->id]);
        $this->taking->start(array_values(array_diff($subjectIds, $current)), [$student->id]);
        $this->version->bumpRoster(); // 受講生が変わると、教室ごとの授業のキャッシュも変わる（ClassroomLessonCache）
    }

    /**
     * 授業ごとの教室を、この年度の分だけ入れ直す（受講しなくなった授業の分も消える）
     *   受講する授業で、授業がある曜日で、その曜日の「教室と担当教師」の行にある教室だけを保存する
     *   それ以外（「指定なし」・授業の時間割から消えた教室）は保存しない（画面では選べないので、エラーにはしない）
     *
     * @param  array<int, int>  $subjectIds
     * @param  array<mixed>  $input  授業ID => 曜日 => 教室ID
     */
    private function saveRooms(Student $student, AcademicYear $year, array $subjectIds, array $input): void
    {
        $subjects = Subject::with('schedules.rooms')
            ->where('academic_year_id', $year->id)
            ->whereIn('id', $subjectIds)
            ->get()
            ->keyBy('id');

        $rows = [];
        foreach ($input as $subjectId => $days) {
            $subject = is_numeric($subjectId) ? $subjects->get((int) $subjectId) : null;
            if ($subject === null || ! is_array($days)) {
                continue;
            }
            foreach ($days as $day => $classroomId) {
                if (! is_numeric($day) || ! is_numeric($classroomId)) {
                    continue;
                }
                $schedule = $subject->schedules->firstWhere('day_of_week', (int) $day);
                if ($schedule !== null && $schedule->rooms->contains('classroom_id', (int) $classroomId)) {
                    $rows[] = ['subject_id' => $subject->id, 'student_id' => $student->id, 'day_of_week' => (int) $day, 'classroom_id' => (int) $classroomId];
                }
            }
        }

        DB::table(self::ROOMS)
            ->where('student_id', $student->id)
            ->whereIn('subject_id', $year->subjects()->pluck('id'))
            ->delete();
        if ($rows !== []) {
            DB::table(self::ROOMS)->insert($rows);
        }
    }
}
