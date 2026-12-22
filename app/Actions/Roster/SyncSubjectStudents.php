<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\Enrollment;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

// 授業の画面（Admin\SubjectController）から、授業を受けるクラス・受講生・受講生ごとの教室を保存する
//   授業の行・曜日と時限の保存と同じトランザクションの中で呼ぶ（ここではトランザクションを始めない）
//   生徒の画面からの保存（受講する授業と、授業ごとの教室）は SyncStudentSubjects
final class SyncSubjectStudents
{
    // 受講生ごとの教室（授業・生徒・曜日 => 教室）。授業の画面の「生徒入力」と、生徒の画面の「受講する授業」の教室の列で選ぶ
    private const ROOMS = 'subject_student_rooms';

    /**
     * 受講生と、受講生ごとの教室を保存する。[受講生になった人数, 受講生から外れた人数] を返す
     *   $students が null … 「生徒入力」の欄がない保存（いままでどおり、選んだクラスの生徒を受講生にそろえる。syncClasses()）
     *   そうでなければ … 「生徒入力」の表のとおりにする（表でチェックした生徒だけが受講生。クラスの生徒でも、チェックを外せば受講生にしない）
     *                    受講生ごとの教室は、この授業の分を全部消してから入れ直す（外れた生徒・選ばなくなった曜日の分も消える）
     *
     * @param  array<int, int>  $classIds  授業を受けるクラス
     * @param  array{ids: array<int, int>, rooms: list<array{student_id: int, day_of_week: int, classroom_id: int}>}|null  $students
     *                                                                                                                                rooms は、受講生・授業がある曜日・その曜日の教室の行に入っている教室だけにそろえたもの（呼ぶ側で確かめておく）
     * @return array{0: int, 1: int}
     */
    public function handle(Subject $subject, array $classIds, ?array $students): array
    {
        if ($students === null) {
            return [$this->syncClasses($subject, $classIds), 0];
        }

        $subject->schoolClasses()->sync($classIds);
        $changes = $subject->students()->sync($students['ids']);

        DB::table(self::ROOMS)->where('subject_id', $subject->id)->delete();
        foreach (array_chunk($students['rooms'], 500) as $chunk) {
            DB::table(self::ROOMS)->insert(array_map(static fn (array $row): array => $row + ['subject_id' => $subject->id], $chunk));
        }

        return [count($changes['attached']), count($changes['detached'])];
    }

    /**
     * 保存してある受講生ごとの教室（生徒ID => 曜日 => 教室ID）。授業の画面の「生徒入力」の初期値
     *
     * @return array<int, array<int, int>>
     */
    public function savedRooms(Subject $subject): array
    {
        $rooms = [];
        foreach (DB::table(self::ROOMS)->where('subject_id', $subject->id)->get() as $row) {
            $rooms[(int) $row->student_id][(int) $row->day_of_week] = (int) $row->classroom_id;
        }

        return $rooms;
    }

    /**
     * 授業を受けるクラスを保存して、そのクラスの生徒を受講生にそろえる。新しく受講生になった人数を返す
     *   ・選んだクラスに在籍している生徒は、全員この授業の受講生にする（すでに受講生の生徒はそのまま）
     *   ・外したクラスの生徒は、受講生からも外す（出席記録は消えない）
     *   ・クラスを選んでいない授業は何も変えない（受講生は「生徒」の画面で1人ずつ設定する）
     *
     * @param  array<int, int>  $classIds
     */
    private function syncClasses(Subject $subject, array $classIds): int
    {
        $changes = $subject->schoolClasses()->sync($classIds);

        // クラスは年度ごとに別の行なので、クラスの在籍 ＝ その年度の、そのクラスの生徒
        if ($changes['detached'] !== []) {
            $subject->students()->detach(Enrollment::whereIn('school_class_id', $changes['detached'])->pluck('student_id'));
        }
        $added = $subject->students()->syncWithoutDetaching(Enrollment::whereIn('school_class_id', $classIds)->pluck('student_id'));

        return count($added['attached']);
    }
}
