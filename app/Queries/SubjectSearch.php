<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Subject;
use App\Queries\Concerns\FiltersSubjects;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * 管理者の授業一覧の検索・絞り込み（Admin\SubjectController::index。以前はコントローラーの中に書いていた）
 *   URL の ?q=・?term=・?period=・?grade=・?class_id=・?students= を読み、おかしな値は「すべて」にそろえる
 *   apply() で授業のクエリに条件を足し、viewData() で画面の絞り込み欄に渡す値を返す
 *   期間・時限・受講生徒数の絞り込みは、教師の担当授業一覧と共通（FiltersSubjects）
 */
final class SubjectSearch
{
    use FiltersSubjects; // termOptions()・termChoice()・periodChoice()・studentsChoice()・whereTerm()・wherePeriod()・whereStudentCount()

    public readonly string $q;              // 検索の文字（前後の空白を除いたもの）

    /** @var list<string> */
    public readonly array $keywords;        // 検索の文字を空白（全角も）で区切ったもの（すべてに当てはまる授業だけ）

    /** @var array<string, string> */
    public readonly array $terms;           // 期間の選択肢（この年度の授業にある期間。キー => 表示）

    public readonly string $term;           // 期間（$terms のキー。'' ならすべて）

    public readonly int $period;            // 時限（0 ならすべて）

    public readonly int $maxGrade;          // 学年の選択肢の上限（いちばん長い学科の年数）

    public readonly int $grade;             // 学年（0 ならすべて）

    public readonly int|string $classId;    // クラス（'none' … クラスを選んでいない授業だけ／0 … すべて）

    public readonly string $students;       // 受講生徒数（STUDENT_RANGES のキー。'' ならすべて）

    public function __construct(Request $request, AcademicYear $year)
    {
        // 検索の文字（空のときや、URL をいじって文字以外が送られてきたときは絞り込まない）
        // 空白（全角の空白も）で区切って、キーワードごとに分ける（例：「数学 山田」→ 両方に当てはまる授業だけ）
        $input = $request->query('q');
        $this->q = is_string($input) ? trim($input) : '';
        $this->keywords = preg_split('/[\s　]+/u', $this->q, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // 期間：この年度の授業にある期間（選択肢のキー）だけ受け付ける。それ以外は「すべて」
        $this->terms = $this->termOptions($year->subjects());
        $this->term = $this->termChoice($request, $this->terms);
        // 時限・学年：範囲の外や数字以外は 0（すべて）
        $this->period = $this->periodChoice($request);
        $this->maxGrade = Department::maxYears();
        $grade = $request->integer('grade');
        $this->grade = $grade >= 1 && $grade <= $this->maxGrade ? $grade : 0;
        // クラス：'none' ならクラスを選んでいない授業だけ。数字ならそのクラスの授業。どちらでもなければ 0（すべて）
        $this->classId = $request->query('class_id') === 'none' ? 'none' : max(0, $request->integer('class_id'));
        // 受講生徒数：STUDENT_RANGES のキーだけ受け付ける。それ以外は「すべて」
        $this->students = $this->studentsChoice($request);
    }

    /**
     * 授業のクエリに、検索・絞り込みの条件を足す（並び替えは足さない）
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function apply(Builder $query): Builder
    {
        $classId = $this->classId;

        $query
            ->when($this->term !== '', fn (Builder $w) => $this->whereTerm($w, $this->term))
            // その時限を含む曜日がある授業（例：3限 → 「水曜 3〜5限」の授業も入る）
            ->when($this->period > 0, fn (Builder $w) => $this->wherePeriod($w, $this->period))
            ->when($this->grade > 0, fn (Builder $w) => $w->where('grade', $this->grade))
            ->when($classId === 'none', fn (Builder $w) => $w->doesntHave('schoolClasses'))
            ->when(is_int($classId) && $classId > 0, fn (Builder $w) => $w->whereHas('schoolClasses', fn (Builder $c) => $c->whereKey($classId)));

        // 受講生徒数で絞り込む（has('students', '>=', 21) …「受講生が21人以上いる授業」）
        if ($this->students !== '') {
            $this->whereStudentCount($query, $this->students);
        }

        // キーワードが、授業名・担当の教師の名前・クラス名のどれかに含まれる授業
        foreach ($this->keywords as $keyword) {
            $like = Like::contains($keyword); // 入力の % と _ は、その文字として探す
            $query->where(fn (Builder $w) => $w
                ->whereRaw(Like::sql('name'), [$like])
                ->orWhereHas('teachers', fn (Builder $t) => $t->whereRaw(Like::sql('name'), [$like]))
                ->orWhereHas('schoolClasses', fn (Builder $c) => $c->whereRaw(Like::sql('name'), [$like])));
        }

        return $query;
    }

    // 何か1つでも絞り込んでいるか（「クリア」の表示に使う）
    public function filtering(): bool
    {
        return $this->q !== '' || $this->term !== '' || $this->period > 0 || $this->grade > 0 || $this->classId !== 0 || $this->students !== '';
    }

    /**
     * 画面の絞り込み欄に渡す値（以前、コントローラーが compact() で渡していたものと同じ名前）
     *   studentRanges のキー '0' は、PHP の配列では数字の 0 になる（int|string）
     *
     * @return array{terms: array<string, string>, maxPeriod: int, maxGrade: int, studentRanges: array<int|string, array{label: string, min: int, max: int|null}>, q: string, term: string, period: int, grade: int, classId: int|string, students: string, filtering: bool}
     */
    public function viewData(): array
    {
        return [
            'terms' => $this->terms,                 // 期間（キー => 「4月1日 - 9月30日」「通年」）
            'maxPeriod' => Subject::maxPeriod(),     // 時限（1〜最後の時限）
            'maxGrade' => $this->maxGrade,           // 学年（1〜いちばん長い学科の年数）
            'studentRanges' => self::STUDENT_RANGES, // 受講生徒数
            'q' => $this->q,
            'term' => $this->term,
            'period' => $this->period,
            'grade' => $this->grade,
            'classId' => $this->classId,
            'students' => $this->students,
            'filtering' => $this->filtering(),
        ];
    }
}
