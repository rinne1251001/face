<?php

declare(strict_types=1);

namespace App\Queries\Concerns;

use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;

// 授業一覧の「期間・時限・受講生徒数」での絞り込み（管理者の授業一覧の SubjectSearch と、教師の担当授業一覧で使う）
//   以前は App\Http\Controllers\Concerns にあった（コントローラーの外の SubjectSearch からも使うので、ここに移した）
trait FiltersSubjects
{
    // 受講生徒数での絞り込みの選択肢（URL の ?students= の値 => 表示と人数の範囲。max が null なら上限なし）
    private const STUDENT_RANGES = [
        '0' => ['label' => '0人', 'min' => 0, 'max' => 0],
        '1-20' => ['label' => '1〜20人', 'min' => 1, 'max' => 20],
        '21-40' => ['label' => '21〜40人', 'min' => 21, 'max' => 40],
        '41-60' => ['label' => '41〜60人', 'min' => 41, 'max' => 60],
        '61-' => ['label' => '61人以上', 'min' => 61, 'max' => null],
    ];

    // 授業の期間（絞り込みの選択肢。キー => 表示。開始日の順で、通年が先）
    //   $subjects は選択肢を作る授業（例：$year->subjects()、$teacher->subjects()->where(...)）
    //   キーは「開始日~終了日」（例：2026-04-01~2026-09-30）。開始日・終了日がどちらも空（通年）なら 'none'
    /**
     * @param  Builder<Subject>|Relation<Subject, *, *>  $subjects
     * @return array<string, string>
     */
    protected function termOptions(Builder|Relation $subjects): array
    {
        return $subjects
            ->select(['subjects.start_date', 'subjects.end_date'])
            ->distinct()
            ->orderBy('subjects.start_date')
            ->orderBy('subjects.end_date')
            ->get()
            ->mapWithKeys(fn (Subject $subject) => [
                $subject->start_date === null && $subject->end_date === null
                    ? 'none'
                    : $subject->start_date?->toDateString().'~'.$subject->end_date?->toDateString() => $subject->term_label,
            ])
            ->all();
    }

    // URL の ?term= が選択肢のキーならその値、そうでなければ ''（すべて）
    /** @param  array<string, string>  $terms */
    protected function termChoice(Request $request, array $terms): string
    {
        $term = $request->query('term');

        return is_string($term) && array_key_exists($term, $terms) ? $term : '';
    }

    // URL の ?period= が 1〜最後の時限ならその時限、そうでなければ 0（すべて）
    protected function periodChoice(Request $request): int
    {
        $period = $request->integer('period');

        return $period >= 1 && $period <= Subject::maxPeriod() ? $period : 0;
    }

    // URL の ?students= が STUDENT_RANGES のキーならその値、そうでなければ ''（すべて）
    protected function studentsChoice(Request $request): string
    {
        $students = $request->query('students');

        return is_string($students) && array_key_exists($students, self::STUDENT_RANGES) ? $students : '';
    }

    // 期間で絞り込む（$term は termOptions() のキー）
    /** @param  Builder<Subject>  $query */
    protected function whereTerm(Builder $query, string $term): void
    {
        [$start, $end] = $term === 'none' ? ['', ''] : explode('~', $term, 2);

        // 日付は whereDate で比べる（SQLite では「2026-04-01 00:00:00」の形で保存されることがあるため）
        if ($start === '') {
            $query->whereNull('subjects.start_date');
        } else {
            $query->whereDate('subjects.start_date', $start);
        }
        if ($end === '') {
            $query->whereNull('subjects.end_date');
        } else {
            $query->whereDate('subjects.end_date', $end);
        }
    }

    // その時限を含む曜日がある授業（例：3限 → 「水曜 3〜5限」の授業も入る）
    /** @param  Builder<Subject>  $query */
    protected function wherePeriod(Builder $query, int $period): void
    {
        $query->whereHas('schedules', fn ($s) => $s
            ->where('period_start', '<=', $period)
            ->where('period_end', '>=', $period));
    }

    // 受講生徒数で絞り込む（whereHas('students', …, '>=', 21) …「受講生が21人以上いる授業」。$students は STUDENT_RANGES のキー）
    //   数えるのは、授業の年度に在籍している受講生だけ（一覧の「受講生徒数」と同じ。Subject::enrolledStudentsOnly()）
    /** @param  Builder<Subject>  $query */
    protected function whereStudentCount(Builder $query, string $students): void
    {
        $range = self::STUDENT_RANGES[$students];
        $query->whereHas('students', Subject::enrolledStudentsOnly(), '>=', $range['min']);
        if ($range['max'] !== null) {
            $query->whereHas('students', Subject::enrolledStudentsOnly(), '<=', $range['max']);
        }
    }
}
