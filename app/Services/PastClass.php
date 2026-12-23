<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SchoolClass;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * 前にいたクラス（past_classes）：年度の途中でクラスを替えた生徒が、いつからいつまで、どのクラスにいたか
 *   過去の日の出欠を、いまのクラスではなく、その日のクラスで判定するため（クラスの授業変更・担任のクラスの表・出席率）
 *   ・いまのクラスは、これまでどおり enrollments にある（在籍は、1人・1年度に1行のまま。名簿・人数・受付は、これを見る）
 *   ・この表に入れるのは、終わったクラスだけ。クラスを替えていない生徒の行はない
 *   ・ある日のクラス … その日が期間に入る行があれば、そのクラス。なければ、いまのクラス（enrollments.school_class_id）
 *     クラスが未定だった間は、行を作らない（あとで決まったクラスに、はじめからいたものとして扱う。これまでと同じ）
 *   期間の書き方（starts_on・ends_on）は TakingPeriod と同じ。変えるのは App\Actions\Roster\ChangeClass だけ
 */
final class PastClass
{
    public const TABLE = 'past_classes';

    // その日のクラス（joinOn() を付けたクエリで使う SQL。クラスが未定なら null）
    public const CLASS_ID = 'coalesce(past_classes.school_class_id, enrollments.school_class_id)';

    /**
     * enrollments を join したクエリに、その日に前のクラスにいたか（いなければ null の行）をつなぐ
     *   期間は重ならないので、行は増えない
     *
     * @param  string  $day  'Y-m-d'
     */
    public static function joinOn(Builder $query, string $day): Builder
    {
        return $query->leftJoin(self::TABLE, static fn (JoinClause $join): JoinClause => $join
            ->on(self::TABLE.'.enrollment_id', '=', 'enrollments.id')
            ->where(self::TABLE.'.starts_on', '<', CarbonImmutable::parse($day)->addDay()->toDateString()) // 比べ方は TakingPeriod::whereTaking() と同じ
            ->where(self::TABLE.'.ends_on', '>=', $day));
    }

    /**
     * その日に、このクラスにいた生徒（いまはほかのクラスの生徒も。いまのクラスでも、その日はほかのクラスにいた生徒は入れない）
     *
     * @return array<int, string|null> 生徒ID => そのときの出席番号（未定なら null）
     */
    public static function membersOn(SchoolClass $class, string $day): array
    {
        $members = [];
        self::joinOn(DB::table('enrollments')->where('enrollments.academic_year_id', $class->academic_year_id), $day)
            ->whereRaw(self::CLASS_ID.' = ?', [$class->id])
            ->select(['enrollments.student_id', self::TABLE.'.enrollment_id as was_past', self::TABLE.'.attend_number as past_number', 'enrollments.attend_number'])
            ->get()
            ->each(static function (object $row) use (&$members): void {
                $number = $row->was_past === null ? $row->attend_number : $row->past_number;
                if (is_numeric($row->student_id)) {
                    $members[(int) $row->student_id] = is_scalar($number) ? (string) $number : null;
                }
            });

        return $members;
    }

    /**
     * 生徒ごとの、その年度の前のクラスと期間（クラスを替えていない生徒は入れない）
     *
     * @param  array<array-key, int>  $studentIds
     * @return array<int, list<array{0: int, 1: string, 2: string}>> 生徒ID => [クラスID, 初日, 最後の日] の一覧（古い順）
     */
    public static function ofStudents(array $studentIds, int $academicYearId): array
    {
        $past = [];
        foreach (array_chunk(array_values($studentIds), 1000) as $chunk) {
            DB::table(self::TABLE)
                ->join('enrollments', 'enrollments.id', '=', self::TABLE.'.enrollment_id')
                ->where('enrollments.academic_year_id', $academicYearId)
                ->whereIn('enrollments.student_id', $chunk)
                ->orderBy('enrollments.student_id')
                ->orderBy(self::TABLE.'.starts_on')
                ->get(['enrollments.student_id', self::TABLE.'.school_class_id', self::TABLE.'.starts_on', self::TABLE.'.ends_on'])
                ->each(static function (object $row) use (&$past): void {
                    if (is_numeric($row->student_id) && is_numeric($row->school_class_id)) {
                        $past[(int) $row->student_id][] = [(int) $row->school_class_id, ...TakingPeriod::of($row)];
                    }
                });
        }

        return $past;
    }

    /**
     * その日のクラス
     *
     * @param  array<int, int|null>  $current  生徒ID => いまのクラスID（未定なら null）
     * @param  array<int, list<array{0: int, 1: string, 2: string}>>  $past  ofStudents()
     * @return array<int, int|null> 生徒ID => その日のクラスID
     */
    public static function classesOn(array $current, array $past, string $day): array
    {
        foreach ($past as $studentId => $periods) {
            foreach ($periods as [$classId, $start, $end]) {
                if (array_key_exists($studentId, $current) && $start <= $day && $day <= $end) {
                    $current[$studentId] = $classId;
                }
            }
        }

        return $current;
    }
}
