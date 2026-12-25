<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\SubjectScheduleRoom;
use App\Services\TakingPeriod;
use App\Services\TimetableVersion;
use Illuminate\Support\Facades\DB;

// クラスの画面（Admin\SchoolClassController の追加・編集）から、クラスが受ける授業と、授業ごとの教室を保存する
//   授業の画面の「クラス」と同じもの（school_class_subject）を、クラスの側から変える。授業の画面で保存したときと同じ形にそろえる
//     ・受ける授業にした … このクラスの生徒を、その授業の受講生にする。時間割の曜日ごとに「教室と担当教師」のクラスの行を作る
//     ・受けなくした   … このクラスの生徒は、その授業の受講をやめる（それまでの出欠は残る。ChangeTaking）。クラスの行と、生徒ごとの教室も消す
//     ・そのまま       … 受講生は変えない（授業の画面の「生徒入力」で外した生徒を、戻してしまわないように）
//   「受ける授業にした」「受けなくした」は、画面を開いたとき（OpenedSubjects）と比べて決める
//     画面を開いている間に、ほかの画面で足した・外した授業は、そのままにして、保存のあとで知らせる（SubjectChanges）
//   授業ごとの教室 … 曜日ごとの、このクラスの行の教室（「指定なし」なら空。そのときは授業の「教室だけの行」→ ホームルームの教室 の順。LessonPlaces）
//     クラスごとに決めない授業（rooms_by_class = false。クラスが混ざった授業）には、クラスの行を作らない。教室は授業の「教室だけの行」のまま
//   クラスの行が変わると、教室のカメラが受け付ける授業も変わるので、時間割の版を上げる（TimetableVersion）
//   クラスの行・担任の保存と同じトランザクションの中で呼ぶ（ここではトランザクションを始めない）
//   授業の画面からの保存は SyncSubjectStudents、生徒の画面からの保存は SyncStudentSubjects
final readonly class SyncClassSubjects
{
    // 受講生ごとの教室（授業・生徒・曜日 => 教室）。SyncSubjectStudents・SyncStudentSubjects と同じ表
    private const STUDENT_ROOMS = 'subject_student_rooms';

    public function __construct(
        private TimetableVersion $version,
        private ChangeTaking $taking,
    ) {}

    /**
     * 受ける授業と、授業ごとのクラスの行の教室を保存する（画面を開いたときと比べて、この画面で変えた分だけ）
     *
     * @param  list<int>  $subjectIds  受ける授業（入力のチェックで、クラスの年度の授業だけにしてある）
     * @param  array<mixed>|null  $rooms  授業ID => 曜日 => 教室ID（空は「指定なし」）。教室の列がない画面からの保存なら null（教室は変えない）
     */
    public function handle(SchoolClass $schoolClass, array $subjectIds, ?array $rooms, OpenedSubjects $opened): SubjectChanges
    {
        // 授業の画面の保存（SyncSubjectStudents::ensureNotChanged()）と、1つずつ順番に進むように、授業の行を先にロックする
        Subject::query()->whereKey([...$subjectIds, ...$opened->ids])->orderBy('id')->lockForUpdate()->get(['id']);

        $current = self::ints($schoolClass->subjects()->pluck('subjects.id')->all());
        $added = array_values(array_diff($opened->added($subjectIds), $current));
        $removed = array_values(array_intersect($opened->removed($subjectIds), $current));
        $schoolClass->subjects()->attach($added);
        $schoolClass->subjects()->detach($removed);

        // このクラスの生徒（クラスは年度ごとに別の行なので、クラスの在籍 ＝ その年度の、そのクラスの生徒）
        $studentIds = self::ints(Enrollment::query()->where('school_class_id', $schoolClass->id)->pluck('student_id')->all());

        $stopped = $this->removeFrom($schoolClass, $removed, $studentIds);
        $started = [];
        foreach ($added as $subjectId) {
            $started[$subjectId] = $this->taking->start([$subjectId], $studentIds);
        }
        // クラスの行は、この画面に出ていて、いまも受けている授業だけ
        $rowsChanged = $this->saveClassRows($schoolClass, array_values(array_intersect($subjectIds, [...$current, ...$added])), $rooms, $opened);

        if ($added !== [] || $removed !== [] || $rowsChanged) {
            $this->version->bump();
        }

        return new SubjectChanges($started, $stopped, $opened->changedElsewhere($current, [...$added, ...$removed]), countStudents: true);
    }

    /**
     * 受けなくした授業から、このクラスの生徒とクラスの行を外す
     *   生徒ごとの教室も消す（受講生でなくなった授業の教室は使わない。また受講生になったときに、古い教室が出てこないように）
     *
     * @param  list<int>  $subjectIds
     * @param  list<int>  $studentIds
     * @return array<int, int> 授業ID => 受講をやめた人数
     */
    private function removeFrom(SchoolClass $schoolClass, array $subjectIds, array $studentIds): array
    {
        $stopped = [];
        foreach ($subjectIds as $subjectId) {
            $stopped[$subjectId] = $this->taking->stop([$subjectId], $studentIds);
        }
        if ($subjectIds === []) {
            return $stopped;
        }
        if ($studentIds !== []) {
            DB::table(self::STUDENT_ROOMS)->whereIn('subject_id', $subjectIds)->whereIn('student_id', $studentIds)->delete();
        }
        SubjectScheduleRoom::query()
            ->where('school_class_id', $schoolClass->id)
            ->whereIn('subject_schedule_id', SubjectSchedule::query()->whereIn('subject_id', $subjectIds)->where('ends_on', TakingPeriod::NO_END)->select('id')) // いまの時間割だけ（前の時間割の行は、記録として残す）
            ->delete();

        return $stopped;
    }

    /**
     * 受ける授業の、曜日ごとのクラスの行をそろえる。何か変えたら true（クラスごとに決める授業 rooms_by_class だけ）
     *   ・行がない曜日 … 作る（教室の列で選んだ教室。送られてこなければ未設定。担当教師は未設定）
     *   ・行がある曜日 … この画面で教室を変えたときだけ、入れ替える（担当教師はそのまま。ほかの画面で変えた教室を戻さないように）
     *
     * @param  list<int>  $subjectIds
     * @param  array<mixed>|null  $rooms
     */
    private function saveClassRows(SchoolClass $schoolClass, array $subjectIds, ?array $rooms, OpenedSubjects $opened): bool
    {
        $changed = false;
        $schedules = SubjectSchedule::query()
            ->whereIn('subject_id', Subject::query()->whereKey($subjectIds)->where('rooms_by_class', true)->select('id'))
            ->where('ends_on', TakingPeriod::NO_END) // いまの時間割だけ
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
            } elseif ($sent !== false && $row->classroom_id !== $sent && $opened->changedRoom((int) $schedule->subject_id, $schedule->day_of_week, $sent)) {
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
