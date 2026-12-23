<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Exceptions\RosterChanged;
use App\Models\Enrollment;
use App\Models\Subject;
use App\Services\TakingPeriod;
use Illuminate\Support\Facades\DB;

// 授業の画面（Admin\SubjectController）から、授業を受けるクラス・受講生・受講生ごとの教室を保存する
//   授業の行・曜日と時限の保存と同じトランザクションの中で呼ぶ（ここではトランザクションを始めない）
//   受講生を外しても、行は消さずに、受講の最後の日を入れる（ChangeTaking。それまでの出欠は、表にも集計にも残る）
//   生徒の画面からの保存（受講する授業と、授業ごとの教室）は SyncStudentSubjects
final readonly class SyncSubjectStudents
{
    // 受講生ごとの教室（授業・生徒・曜日 => 教室）。授業の画面の「生徒入力」と、生徒の画面の「受講する授業」の教室の列で選ぶ
    private const ROOMS = 'subject_student_rooms';

    public function __construct(private ChangeTaking $taking) {}

    /**
     * 画面を開いたあとで、受講生が変わっていないか確かめる（授業を保存するトランザクションの、いちばん先に呼ぶ）
     *   授業の行をロックしてから、いまの受講生を読む（同じ授業の保存は、1つずつ順番に進む）
     *   変わっていても、いまの受講生が、保存しようとしている受講生ともう同じなら、そのまま進む（保存のボタンを2回押したとき など）
     *
     * @param  array{ids: list<int>, before: list<int>}|null  $students  保存する受講生と、画面を開いたときの受講生（SubjectInput::$students）
     *
     * @throws RosterChanged
     */
    public function ensureNotChanged(Subject $subject, ?array $students): void
    {
        Subject::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail(['id']);
        if ($students === null) {
            return;
        }

        $current = $this->currentIds($subject);
        $added = array_values(array_diff($current, $students['before']));
        $removed = array_values(array_diff($students['before'], $current));
        $same = array_diff($current, $students['ids']) === [] && array_diff($students['ids'], $current) === [];
        if (($added !== [] || $removed !== []) && ! $same) {
            throw new RosterChanged($added, $removed, $current);
        }
    }

    /**
     * 受講生と、受講生ごとの教室を保存する。[受講生になった人数, 受講生から外れた人数] を返す
     *   $students が null … 「生徒入力」の欄がない保存（いままでどおり、選んだクラスの生徒を受講生にそろえる。syncClasses()）
     *   そうでなければ … 「生徒入力」の表のとおりにする（表でチェックした生徒だけが受講生。クラスの生徒でも、チェックを外せば受講生にしない）
     *                    受講を始める日は、表で入れた日（なければ ChangeTaking が決める）。外した生徒は、受講をやめる（never なら、最初から受けていなかったことにする）
     *                    受講生ごとの教室は、この授業の分を全部消してから入れ直す（外れた生徒・選ばなくなった曜日の分も消える）
     *
     * @param  list<int>  $classIds  授業を受けるクラス
     * @param  array{ids: list<int>, starts: array<int, string>, before: list<int>, never: bool, rooms: list<array{student_id: int, day_of_week: int, classroom_id: int}>}|null  $students  SubjectInput::$students
     * @return array{0: int, 1: int}
     */
    public function handle(Subject $subject, array $classIds, ?array $students): array
    {
        if ($students === null) {
            return $this->syncClasses($subject, $classIds);
        }

        $subject->schoolClasses()->sync($classIds);
        $removed = $this->taking->stop([$subject->id], array_values(array_diff($this->currentIds($subject), $students['ids'])), $students['never']);
        $added = $this->taking->start([$subject->id], $students['ids'], $students['starts']);

        DB::table(self::ROOMS)->where('subject_id', $subject->id)->delete();
        foreach (array_chunk($students['rooms'], 500) as $chunk) {
            DB::table(self::ROOMS)->insert(array_map(static fn (array $row): array => $row + ['subject_id' => $subject->id], $chunk));
        }

        return [$added, $removed];
    }

    /**
     * いまの受講生の、受講を始めた日（生徒ID => 'Y-m-d'。年度の最初からなら ''）。授業の画面の「生徒入力」の初期値
     *
     * @return array<int, string>
     */
    public function startsForForm(Subject $subject): array
    {
        $starts = [];
        foreach (DB::table(TakingPeriod::TABLE)->where('subject_id', $subject->id)->where('ends_on', TakingPeriod::NO_END)->get() as $row) {
            if (is_numeric($row->student_id)) {
                $starts[(int) $row->student_id] = self::startForForm(TakingPeriod::of($row)[0]);
            }
        }

        return $starts;
    }

    // これから足す生徒の、受講を始める日の初期値（'Y-m-d'。年度の最初からなら ''）
    public function defaultStartForForm(Subject $subject): string
    {
        return $subject->exists ? self::startForForm($this->taking->changeDays([$subject->id])[$subject->id]) : '';
    }

    private static function startForForm(string $day): string
    {
        return $day === TakingPeriod::FROM_START ? '' : $day;
    }

    /** @return list<int> いまの受講生（ID の順） */
    private function currentIds(Subject $subject): array
    {
        return array_values(DB::table(TakingPeriod::TABLE)
            ->where('subject_id', $subject->id)
            ->where('ends_on', TakingPeriod::NO_END)
            ->orderBy('student_id')
            ->pluck('student_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());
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
     * 授業を受けるクラスを保存して、そのクラスの生徒を受講生にそろえる。[受講生になった人数, 受講生から外れた人数] を返す
     *   ・選んだクラスに在籍している生徒は、全員この授業の受講生にする（すでに受講生の生徒はそのまま）
     *   ・外したクラスの生徒は、受講をやめる（それまでの出欠は残る）
     *   ・クラスを選んでいない授業は何も変えない（受講生は「生徒」の画面で1人ずつ設定する）
     *
     * @param  list<int>  $classIds
     * @return array{0: int, 1: int}
     */
    private function syncClasses(Subject $subject, array $classIds): array
    {
        $changes = $subject->schoolClasses()->sync($classIds);

        // クラスは年度ごとに別の行なので、クラスの在籍 ＝ その年度の、そのクラスの生徒
        $studentsIn = static fn (array $ids): array => $ids === [] ? [] : array_values(Enrollment::query()->whereIn('school_class_id', $ids)
            ->pluck('student_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());

        $removed = $this->taking->stop([$subject->id], $studentsIn($changes['detached']));
        $added = $this->taking->start([$subject->id], $studentsIn($classIds));

        return [$added, $removed];
    }
}
