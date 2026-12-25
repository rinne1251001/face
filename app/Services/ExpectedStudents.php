<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\StudentLeave;
use App\Models\Subject;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * そのコマを、だれが受けるはずだったか（出席率 AttendanceStats と、これまでの出席の表 AttendanceHistory で使う）
 *   記録がない生徒を「欠席」に数えるかは、ここだけで決める
 *
 * 受けるはずの生徒（on()）
 *   ・授業の年度に在籍している受講生で、その日が受講の期間の中（TakingPeriod）
 *   ・その日に、休学中でも退学済みでもない（StudentLeave）
 *   ・その日のクラス（年度の途中で替えた生徒は、替える前の日なら前のクラス。PastClass）が、そのコマを受けるクラス（classesTaking()）
 *     クラスの条件は、出席一覧の表・受付と同じ LessonRoster::classTakes()（クラス未定の生徒は、どのコマでも受けるものとする）
 *   時間割も、その日のもの（年度の途中で変えたら、変える前の日は前の時間割。Subject::scheduleOn()）
 *
 * 読んだ受講生は、同じ画面の中で何度も読まないように覚えておく（AttendanceStats が、集計ごとに1つ持つ）
 *
 * @phpstan-type Members array{class_of: array<int, int|null>, past: array<int, list<array{0: int, 1: string, 2: string}>>, taking: array<int, list<array{0: string, 1: string}>>}
 */
final class ExpectedStudents
{
    /** @var array<int, Members> 授業ID => 受講生（membersOf()） */
    private array $members = [];

    /**
     * 受講生（途中で受講をやめた生徒も）と、この授業の年度のクラス（クラスが未定なら null）・受講の期間。SQL 2本で求める
     *   授業の年度に在籍している受講生だけ（出席一覧の表・受付と同じ。LessonRoster）
     *
     * @return Members 生徒ID => いまのクラスID ／ 生徒ID => 前のクラスと期間（PastClass。替えた生徒だけ） ／ 生徒ID => 受講の期間（TakingPeriod）
     */
    public function membersOf(Subject $subject): array
    {
        return $this->members[$subject->id] ??= self::readMembers($subject);
    }

    /**
     * 受講生のクラスを、授業に覚えさせる（Subject::periodsOn()・classIdsOn() が、受講生と在籍を読み込まないように）
     *   はじめに日付なしで1回呼び、日ごとに調べるときは、その日のクラスにして呼び直す（年度の途中でクラスを替えた生徒がいなければ、どの日も同じ）
     *
     * @param  string|null  $day  'Y-m-d'（省くと、いまのクラス）
     * @return array<int, int|null> 生徒ID => その日のクラスID
     */
    public function useClassesOn(Subject $subject, ?string $day = null): array
    {
        ['class_of' => $classOf, 'past' => $past] = $this->membersOf($subject);
        if ($day !== null && $past === []) {
            return $classOf; // もう覚えさせてある
        }
        $classes = $day === null ? $classOf : PastClass::classesOn($classOf, $past, $day);
        $subject->useClassIds(array_values(array_filter($classes, static fn (?int $id): bool => $id !== null)));

        return $classes;
    }

    /**
     * そのコマを受けるはずの生徒（はじめに useClassesOn() を日付なしで1回呼んでおく）
     *
     * @param  array<int, list<array{0: string, 1: string|null}>>  $away  生徒ID => 休学・退学の期間（StudentLeave::periodsFor()）
     * @return list<int> 生徒ID
     */
    public function on(Subject $subject, CarbonInterface $date, int $period, array $away): array
    {
        $day = $date->toDateString();
        $taking = $this->membersOf($subject)['taking'];
        $classOf = $this->useClassesOn($subject, $day);
        $classIds = self::classesTaking($subject, $date, $period);

        $ids = [];
        foreach ($classOf as $studentId => $classId) {
            if (! TakingPeriod::covers($taking[$studentId] ?? [], $day)) {
                continue;
            }
            if (isset($away[$studentId]) && StudentLeave::covers($away[$studentId], $day)) {
                continue;
            }
            if (LessonRoster::classTakes($classId, $classIds)) {
                $ids[] = $studentId;
            }
        }

        return $ids;
    }

    /**
     * ある日に、このクラスが受けるこの授業の時限（Subject::periodsOn() のうち、このクラスの授業変更でやめた時限は除く）
     *
     * @return list<int>
     */
    public function classPeriodsOn(Subject $subject, int $classId, CarbonInterface $date): array
    {
        return array_values(array_filter(
            $subject->periodsOn($date),
            static fn (int $period): bool => LessonRoster::classTakes($classId, $subject->classIdsOn($date, $period)),
        ));
    }

    /** @return list<int> このクラスに在籍している生徒の ID */
    public function studentIdsOf(SchoolClass $class): array
    {
        return array_values($class->enrollments()->pluck('student_id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all());
    }

    /**
     * このクラスの生徒が受けている、その年度の授業（名前の順。途中で受講をやめた授業も、受けていた間の出欠があるので入れる）
     *   年度と時間割も読んでおく（授業ごとに SQL を出さないため）
     *
     * @param  list<int>  $studentIds  studentIdsOf()
     * @return EloquentCollection<int, Subject>
     */
    public function subjectsOf(SchoolClass $class, array $studentIds): EloquentCollection
    {
        return Subject::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->whereHas('everStudents', static fn (Builder $student): Builder => $student->whereIn('students.id', $studentIds))
            ->with(['academicYear', 'schedules', 'pastSchedules'])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * そのコマを受けるクラス（空なら、クラスで分けていない ＝ 受講生の全員が受ける）
     *   ・その日の時間割にあるコマ … 受講生のクラスから、クラスの授業変更でやめたクラスを除き、代わりに受けるクラスを加える（Subject::classIdsOn()）
     *   ・時間割にないコマ（手動で記録しただけ・年度の最初にさかのぼって時間割を直した など） … 受講生の全員
     *     ただし、授業変更でそのコマをやめたクラスは除く（休講だったクラスの生徒を、欠席に数えないように）
     *
     * @return list<int>
     */
    private static function classesTaking(Subject $subject, CarbonInterface $date, int $period): array
    {
        $classIds = $subject->periodsOn($date) !== [] ? $subject->classIdsOn($date, $period) : [];
        if (in_array($period, $subject->plannedPeriodsOn($date), true)) {
            return $classIds;
        }

        $cancelled = [];
        foreach ($subject->lessonChangesOn($date) as $change) {
            if (self::cancels($change, $subject, $period)) {
                $cancelled[] = $change->school_class_id;
            }
        }

        return $cancelled === []
            ? $classIds
            : array_values(array_unique([...array_diff($subject->classIds(), $cancelled), ...$classIds]));
    }

    // このクラスの授業変更で、この授業のその時限をやめたか
    private static function cancels(ClassLessonChange $change, Subject $subject, int $period): bool
    {
        return $change->from_subject_id === $subject->id && $change->coversPeriod($period);
    }

    /** @return Members */
    private static function readMembers(Subject $subject): array
    {
        $classOf = [];
        $taking = [];
        DB::table('student_subject')
            ->join('enrollments', static fn (JoinClause $join): JoinClause => $join
                ->on('enrollments.student_id', '=', 'student_subject.student_id')
                ->where('enrollments.academic_year_id', '=', $subject->academic_year_id))
            ->where('student_subject.subject_id', $subject->id)
            ->orderBy('student_subject.student_id')
            ->orderBy('student_subject.starts_on')
            ->get(['student_subject.student_id', 'student_subject.starts_on', 'student_subject.ends_on', 'enrollments.school_class_id'])
            ->each(static function (object $row) use (&$classOf, &$taking): void {
                $studentId = is_numeric($row->student_id) ? (int) $row->student_id : 0;
                $classOf[$studentId] = is_numeric($row->school_class_id) ? (int) $row->school_class_id : null;
                $taking[$studentId][] = TakingPeriod::of($row);
            });

        return ['class_of' => $classOf, 'past' => PastClass::ofStudents(array_keys($classOf), $subject->academic_year_id), 'taking' => $taking];
    }
}
