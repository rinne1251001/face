<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Subject;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 授業 → その授業を受けている生徒のクラス（Subject::classIds() と同じ値）を、SQL 1本でまとめて求める
 *   受講生のモデルと在籍（students.enrollments）を読み込まずに済む（授業が多い画面で、何万ものモデルを作らない）
 *   生徒のクラスは、その授業の年度の在籍で決まる。クラスが未定の生徒は数えない（classIds() と同じ）
 *   どの生徒を数えるか（$on）
 *     日付を渡す … その日に受けている生徒（受付・出席の表。年度の途中で受講を始めた・やめた生徒は、受けていた日だけ。TakingPeriod）の、その日のクラス
 *     null       … いまも受けている生徒（カレンダー・名簿。Subject::students() と同じ）
 */
final class SubjectClassMap
{
    /**
     * @param  array<array-key, int>  $subjectIds  キーは問わない（中で重複を除いて並べ直す）
     * @return array<int, list<int>> 授業ID => クラスID の一覧（小さい順。受講生のいない授業は空の配列）
     */
    public function forIds(array $subjectIds, ?CarbonInterface $on = null): array
    {
        $subjectIds = array_values(array_unique(array_map('intval', $subjectIds)));
        if ($subjectIds === []) {
            return [];
        }

        $map = array_fill_keys($subjectIds, []);
        foreach (array_chunk($subjectIds, 1000) as $chunk) {
            [$rows, $classId] = self::withClass($on);
            $rows->whereIn('student_subject.subject_id', $chunk)
                ->whereRaw("{$classId} is not null")
                ->distinct()
                ->orderBy('student_subject.subject_id')
                ->orderBy('class_id')
                ->select('student_subject.subject_id')
                ->selectRaw("{$classId} as class_id")
                ->get()
                ->each(static function (object $row) use (&$map): void {
                    $map[(int) $row->subject_id][] = (int) $row->class_id;
                });
        }

        return $map;
    }

    /**
     * クラス未定の受講生（授業の年度に在籍していて、クラスが決まっていない生徒）がいる授業
     *   授業の年度に在籍していない受講生は、受付の対象にしない（LessonRoster）ので、数えない
     *
     * @param  array<array-key, int>  $subjectIds
     * @return array<int, true> 授業ID => true（いない授業は入れない）
     */
    public function withUnassigned(array $subjectIds, ?CarbonInterface $on = null): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($subjectIds)), 1000) as $chunk) {
            [$rows, $classId] = self::withClass($on);
            foreach ($rows
                ->whereIn('student_subject.subject_id', $chunk)
                ->whereRaw("{$classId} is null")
                ->distinct()
                ->pluck('student_subject.subject_id') as $id) {
                if (is_numeric($id)) {
                    $found[(int) $id] = true;
                }
            }
        }

        return $found;
    }

    /**
     * これらのクラスの生徒がいまも受講している授業（授業ID）。生徒のクラスは、その授業の年度の在籍で決まる
     *
     * @param  array<array-key, int>  $classIds  キーは問わない（中で重複を除いて並べ直す）
     * @return list<int>
     */
    public function subjectIdsTakenBy(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        return array_values(self::taking(null)
            ->join('subjects', 'subjects.id', '=', 'student_subject.subject_id')
            ->join('enrollments', static fn (JoinClause $join): JoinClause => $join
                ->on('enrollments.student_id', '=', 'student_subject.student_id')
                ->on('enrollments.academic_year_id', '=', 'subjects.academic_year_id'))
            ->whereIn('enrollments.school_class_id', array_values(array_unique($classIds)))
            ->distinct()
            ->pluck('student_subject.subject_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * 授業のモデルに、クラスの一覧を入れておく（このあとの classIds()・classIdsOn()・periodsOn() は SQL を出さない）
     *   渡したコレクションをそのまま返す（Eloquent のコレクションなら、modelKeys() などもそのまま使える）
     *
     * @template TSubjects of Collection<int, Subject>
     *
     * @param  TSubjects  $subjects
     * @return TSubjects
     */
    public function apply(Collection $subjects, ?CarbonInterface $on = null): Collection
    {
        $map = $this->forIds($subjects->map(static fn (Subject $subject): int => $subject->id)->all(), $on);
        foreach ($subjects as $subject) {
            $subject->useClassIds($map[$subject->id] ?? []);
        }

        return $subjects;
    }

    /**
     * 数える受講生（taking()）に、授業の年度の在籍をつないだクエリと、クラスの列
     *   日付があれば、その日のクラス（年度の途中でクラスを替えた生徒は、替える前の日なら前のクラス。PastClass）
     *
     * @return array{0: QueryBuilder, 1: literal-string}
     */
    private static function withClass(?CarbonInterface $on): array
    {
        $rows = self::taking($on)
            ->join('subjects', 'subjects.id', '=', 'student_subject.subject_id')
            ->join('enrollments', static fn (JoinClause $join): JoinClause => $join
                ->on('enrollments.student_id', '=', 'student_subject.student_id')
                ->on('enrollments.academic_year_id', '=', 'subjects.academic_year_id'));

        return $on === null
            ? [$rows, 'enrollments.school_class_id']
            : [PastClass::joinOn($rows, $on->toDateString()), PastClass::CLASS_ID];
    }

    // 数える受講生（いちばん上の説明の $on）
    private static function taking(?CarbonInterface $on): QueryBuilder
    {
        $rows = DB::table(TakingPeriod::TABLE);

        return $on === null
            ? $rows->where(TakingPeriod::TABLE.'.ends_on', TakingPeriod::NO_END)
            : TakingPeriod::whereTaking($rows, $on->toDateString());
    }
}
