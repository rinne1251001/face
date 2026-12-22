<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\SubjectScheduleRoom;
use App\Services\TimetableVersion;
use Illuminate\Support\Facades\DB;

// クラスの画面（Admin\SchoolClassController の追加・編集）から、クラスが受ける授業と、授業ごとの教室を保存する
//   授業の画面の「クラス」と同じもの（school_class_subject）を、クラスの側から変える。授業の画面で保存したときと同じ形にそろえる
//     ・受ける授業にした … このクラスの生徒を、その授業の受講生にする。時間割の曜日ごとに「教室と担当教師」のクラスの行を作る
//     ・受けなくした   … このクラスの生徒を、その授業の受講生から外す（出席記録は消えない）。クラスの行と、生徒ごとの教室も消す
//     ・そのまま       … 受講生は変えない（授業の画面の「生徒入力」で外した生徒を、戻してしまわないように）
//   授業ごとの教室 … 曜日ごとの、このクラスの行の教室（「指定なし」なら空。そのときは授業の「教室だけの行」→ ホームルームの教室 の順。LessonPlaces）
//   クラスの行が変わると、教室のカメラが受け付ける授業も変わるので、時間割の版を上げる（TimetableVersion）
//   クラスの行・担任の保存と同じトランザクションの中で呼ぶ（ここではトランザクションを始めない）
//   授業の画面からの保存は SyncSubjectStudents、生徒の画面からの保存は SyncStudentSubjects
final readonly class SyncClassSubjects
{
    // 受講生ごとの教室（授業・生徒・曜日 => 教室）。SyncSubjectStudents・SyncStudentSubjects と同じ表
    private const STUDENT_ROOMS = 'subject_student_rooms';

    public function __construct(private TimetableVersion $version) {}

    /**
     * 受ける授業と、授業ごとのクラスの行の教室を保存する
     *
     * @param  list<int>  $subjectIds  受ける授業（入力のチェックで、クラスの年度の授業だけにしてある）
     * @param  array<mixed>|null  $rooms  授業ID => 曜日 => 教室ID（空は「指定なし」）。教室の列がない画面からの保存なら null（教室は変えない）
     */
    public function handle(SchoolClass $schoolClass, array $subjectIds, ?array $rooms): void
    {
        $changes = $schoolClass->subjects()->sync($subjectIds);
        $attached = self::ints($changes['attached']);
        $detached = self::ints($changes['detached']);

        // このクラスの生徒（クラスは年度ごとに別の行なので、クラスの在籍 ＝ その年度の、そのクラスの生徒）
        $studentIds = self::ints(Enrollment::query()->where('school_class_id', $schoolClass->id)->pluck('student_id')->all());

        $this->removeFrom($schoolClass, $detached, $studentIds);
        if ($studentIds !== []) {
            foreach (Subject::query()->whereIn('id', $attached)->get() as $subject) {
                $subject->students()->syncWithoutDetaching($studentIds);
            }
        }
        $rowsChanged = $this->saveClassRows($schoolClass, $subjectIds, $rooms);

        if ($attached !== [] || $detached !== [] || $rowsChanged) {
            $this->version->bump();
        }
    }

    /**
     * 受けなくした授業から、このクラスの生徒とクラスの行を外す
     *   生徒ごとの教室も消す（受講生でなくなった授業の教室は使わない。また受講生になったときに、古い教室が出てこないように）
     *
     * @param  list<int>  $subjectIds
     * @param  list<int>  $studentIds
     */
    private function removeFrom(SchoolClass $schoolClass, array $subjectIds, array $studentIds): void
    {
        if ($subjectIds === []) {
            return;
        }
        if ($studentIds !== []) {
            foreach (Subject::query()->whereIn('id', $subjectIds)->get() as $subject) {
                $subject->students()->detach($studentIds);
            }
            DB::table(self::STUDENT_ROOMS)->whereIn('subject_id', $subjectIds)->whereIn('student_id', $studentIds)->delete();
        }
        SubjectScheduleRoom::query()
            ->where('school_class_id', $schoolClass->id)
            ->whereIn('subject_schedule_id', SubjectSchedule::query()->whereIn('subject_id', $subjectIds)->select('id'))
            ->delete();
    }

    /**
     * 受ける授業の、曜日ごとのクラスの行をそろえる。何か変えたら true
     *   ・行がない曜日 … 作る（教室の列で選んだ教室。送られてこなければ未設定。担当教師は未設定）
     *   ・行がある曜日 … 教室の列から送られてきたときだけ、教室を入れ替える（担当教師はそのまま）
     *
     * @param  list<int>  $subjectIds
     * @param  array<mixed>|null  $rooms
     */
    private function saveClassRows(SchoolClass $schoolClass, array $subjectIds, ?array $rooms): bool
    {
        $changed = false;
        $schedules = SubjectSchedule::query()
            ->whereIn('subject_id', $subjectIds)
            ->with(['rooms' => fn ($query) => $query->where('school_class_id', $schoolClass->id)])
            ->get();

        foreach ($schedules as $schedule) {
            $sent = self::sentRoom($rooms, (int) $schedule->subject_id, $schedule->day_of_week);
            $row = $schedule->rooms->first();
            if ($row === null) {
                $schedule->rooms()->create([
                    'school_class_id' => $schoolClass->id,
                    'classroom_id' => $sent === false ? null : $sent,
                    'teacher_id' => null,
                ]);
                $changed = true;
            } elseif ($sent !== false && $row->classroom_id !== $sent) {
                $row->update(['classroom_id' => $sent]);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * 教室の列から送られてきた、その授業・曜日の教室（空なら null ＝「指定なし」）。送られてこなかったら false
     *   教室を選べない曜日（時間割入力に教室がない）や、教室の列がない画面からの保存では、送られてこない
     *
     * @param  array<mixed>|null  $rooms
     */
    private static function sentRoom(?array $rooms, int $subjectId, int $day): int|false|null
    {
        $days = $rooms[$subjectId] ?? null;
        if (! is_array($days) || ! array_key_exists($day, $days)) {
            return false;
        }

        return is_numeric($days[$day]) ? (int) $days[$day] : null;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private static function ints(array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids));
    }
}
