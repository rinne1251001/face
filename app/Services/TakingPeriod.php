<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * 受講の期間（student_subject の starts_on・ends_on）：その生徒が、その授業を受けるのは、いつからいつまでか
 *   年度の途中で受講を始めた生徒の、始める前のコマを「欠席」に数えないため・受講をやめた生徒の、それまでの出欠が表から消えないため
 *   ・starts_on … 受講を始める日（この日から受ける）。年度の最初から受けるなら FROM_START
 *   ・ends_on   … 受講の最後の日（この日まで受ける）。終わりを決めていない（いまも受けている）なら NO_END
 *   どちらも null にしない。日付の比較がそのまま書けて、(student_id, subject_id, ends_on) の主キーで、
 *   「いまも受けている行は、1人・1授業に1行まで」をデータベースが守る（null どうしは一意制約に引っかからない）
 *
 * やめたあとで、また受け始めたら、行が2つになる（間の期間は受けていない）
 *
 * 使い分け
 *   ・ある日に受けている生徒（受付・出席一覧・集計）… whereTaking() か covers()
 *   ・これからも受ける生徒（登録の画面・人数・名簿）  … Subject::students()・Student::subjects()（ends_on が NO_END の行だけ）
 *   ・受けたことがある授業（分析）                    … Student::takenSubjects()・Subject::everStudents()
 * 期間を変えるのは App\Actions\Roster\ChangeTaking だけ（attach()・detach()・sync() は使わない。期間が入らず、やめた記録も残らないため）
 */
final class TakingPeriod
{
    public const TABLE = 'student_subject';

    public const FROM_START = '1970-01-01'; // 年度の最初から（表の既定値）

    public const NO_END = '9999-12-31'; // 終わりを決めていない（表の既定値）

    /**
     * その日に受けている行だけに絞る（student_subject を join した・関連で読むクエリに付ける）
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @param  string  $day  'Y-m-d'
     * @return TQuery
     */
    public static function whereTaking(Builder $query, string $day): Builder
    {
        $query
            ->where(self::TABLE.'.starts_on', '<', CarbonImmutable::parse($day)->addDay()->toDateString()) // 比べ方は StudentLeave::whereCovers() と同じ
            ->where(self::TABLE.'.ends_on', '>=', $day);

        return $query;
    }

    /**
     * 期間のどれかに、その日が入るか
     *
     * @param  list<array{0: string, 1: string}>  $periods  [starts_on, ends_on] の一覧（'Y-m-d'）
     */
    public static function covers(array $periods, string $day): bool
    {
        foreach ($periods as [$start, $end]) {
            if ($start <= $day && $day <= $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * 表から読んだ1行（関連で読んだときは $subject->pivot）の期間。データベースによっては時刻が付くので、日付だけにする
     *
     * @return array{0: string, 1: string}
     */
    public static function of(mixed $row): array
    {
        $day = static fn (mixed $value, string $default): string => is_string($value) && $value !== '' ? substr($value, 0, 10) : $default;

        return [$day(data_get($row, 'starts_on'), self::FROM_START), $day(data_get($row, 'ends_on'), self::NO_END)];
    }
}
