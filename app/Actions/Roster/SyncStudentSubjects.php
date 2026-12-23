<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\Subject;
use App\Services\TimetableVersion;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// 生徒の画面（Admin\StudentController の追加・編集）から、受講する授業と、授業ごとの教室を保存する
//   どちらも、その年度の分だけを変える（ほかの年度の受講・教室は残す）
//   画面を開いたとき（OpenedSubjects）と比べて、その画面で変えた分だけを反映する
//     画面を開いている間に、ほかの画面で足した・外した授業は、そのままにして、保存のあとで知らせる（SubjectChanges）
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
     * 受講する授業と、授業ごとの教室を、この年度の分だけ保存する（画面を開いたときと比べて、この画面で変えた分だけ）
     *
     * @param  list<int>  $subjectIds  この年度の受講する授業（入力のチェックで、この年度の授業だけにしてある）
     * @param  array<mixed>|null  $rooms  授業ID => 曜日 => 教室ID（「教室」の列がない画面からの保存なら null。教室は変えない）
     */
    public function handle(Student $student, AcademicYear $year, array $subjectIds, ?array $rooms, OpenedSubjects $opened): SubjectChanges
    {
        $current = $this->currentIds($student, $year);
        $changes = $this->syncSubjects($student, $current, $subjectIds, $opened);

        if ($rooms !== null) {
            $this->saveRooms($student, $year, $subjectIds, $rooms, $opened);
        }

        return $changes;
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

    /** @return list<int> いま受講している、この年度の授業 */
    private function currentIds(Student $student, AcademicYear $year): array
    {
        return array_values($student->subjects()->where('subjects.academic_year_id', $year->id)->pluck('subjects.id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());
    }

    /**
     * 受講する授業のうち、この画面で足した・外した授業だけを変える（ほかの年度の授業は、やめたことにしない）
     *
     * @param  list<int>  $current  いま受講している、この年度の授業
     * @param  list<int>  $subjectIds
     */
    private function syncSubjects(Student $student, array $current, array $subjectIds, OpenedSubjects $opened): SubjectChanges
    {
        $removed = array_values(array_intersect($opened->removed($subjectIds), $current));
        $added = array_values(array_diff($opened->added($subjectIds), $current));
        $this->taking->stop($removed, [$student->id]);
        $this->taking->start($added, [$student->id]);
        $this->version->bumpRoster(); // 受講生が変わると、教室ごとの授業のキャッシュも変わる（ClassroomLessonCache）

        return new SubjectChanges(
            array_fill_keys($added, 1),
            array_fill_keys($removed, 1),
            $opened->changedElsewhere($current, [...$added, ...$removed]),
            countStudents: false,
        );
    }

    /**
     * 授業ごとの教室を、この年度の分だけ保存する（受講しなくなった授業の分は消す）
     *   この画面で変えた教室だけを入れ直す（画面を開いている間に、授業の画面で変えた教室を戻さないように）
     *   受講する授業で、授業がある曜日で、その曜日の「教室と担当教師」の行にある教室だけを保存する
     *   それ以外（「指定なし」・授業の時間割から消えた教室）は保存しない（画面では選べないので、エラーにはしない）
     *
     * @param  list<int>  $subjectIds
     * @param  array<mixed>  $input  授業ID => 曜日 => 教室ID
     */
    private function saveRooms(Student $student, AcademicYear $year, array $subjectIds, array $input, OpenedSubjects $opened): void
    {
        $current = $this->currentIds($student, $year);
        $rows = static fn (): Builder => DB::table(self::ROOMS)->where('student_id', $student->id);
        $rows()->whereIn('subject_id', $year->subjects()->whereKeyNot($current)->select('subjects.id'))->delete();

        $saved = $this->savedRooms($student, $year);
        $subjects = Subject::with('schedules.rooms')
            ->where('academic_year_id', $year->id)
            ->whereIn('id', array_values(array_intersect($subjectIds, $current))) // この画面に出ていて、いまも受けている授業
            ->get();
        foreach ($subjects as $subject) {
            $sentRooms = is_array($input[$subject->id] ?? null) ? $input[$subject->id] : [];
            $days = array_filter([...array_keys($sentRooms), ...array_keys($opened->rooms[$subject->id] ?? [])], is_int(...));
            foreach (array_unique($days) as $day) {
                $sent = $sentRooms[$day] ?? null;
                $sent = is_numeric($sent) ? (int) $sent : null;
                if ($sent !== null && $subject->schedules->firstWhere('day_of_week', $day)?->rooms->contains('classroom_id', $sent) !== true) {
                    $sent = null;
                }
                if (! $opened->changedRoom($subject->id, $day, $sent) || ($saved[$subject->id][$day] ?? null) === $sent) {
                    continue;
                }

                $rows()->where('subject_id', $subject->id)->where('day_of_week', $day)->delete();
                if ($sent !== null) {
                    DB::table(self::ROOMS)->insert(['subject_id' => $subject->id, 'student_id' => $student->id, 'day_of_week' => $day, 'classroom_id' => $sent]);
                }
            }
        }
    }
}
