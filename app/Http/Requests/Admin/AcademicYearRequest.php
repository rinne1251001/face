<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\RequiresFormEnd;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Enrollment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 年度更新の登録（Admin\AcademicYearController::store）
//   画面の表から送られてきた値を、登録する行だけにしてからチェックする（validationData()）
//     ・クラス・授業の表 … 「追加」を押していない予備の行と、コピーのチェックを外した行は除く
//       行の番号（キー）は変えない。エラーの「◯行目」が画面の行と合うようにするため
//     ・個別調整 … 生徒を選んでいない行は除く
//     ・教師コピー … 画面に出ていた教師（listed）のうち、チェック（copy）を外した教師のID（teachers_off）
//   クラスや授業が多い年度だと項目が1000個を超えることがあるので、最後まで届いていなければ、チェックする前に断る（RequiresFormEnd）
//   コピー元の年度（いちばん新しい年度）と進級の対象は、コントローラーでも使うので from()・targets() で渡す
//   チェックを通った値は、型の決まった形で渡す（yearAttributes()・adjustments()・teachersOff()・classRows()・subjectRows()）
class AcademicYearRequest extends FormRequest
{
    use RequiresFormEnd; // フォームの最後の印（form_end）がなければ、保存しない

    private ?AcademicYear $resolvedFrom = null;

    private bool $fromResolved = false;

    /** @var Collection<int, Enrollment>|null */
    private ?Collection $resolvedTargets = null;

    /** @var array<string, mixed>|null */
    private ?array $filtered = null;

    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, mixed> チェックする値（送られてきた値を、登録する行だけにしたもの） */
    public function validationData(): array
    {
        if ($this->filtered !== null) {
            return $this->filtered;
        }

        // 表の行のうち、登録する行だけを残す（キーは変えない）
        $rows = fn (string $key): array => array_filter(
            (array) $this->input($key, []),
            fn ($row) => is_array($row) && ! empty($row['added']) && ! empty($row['copy']),
        );

        return $this->filtered = [
            'year' => $this->input('year'),
            'start_date' => $this->input('start_date'),
            'end_date' => $this->input('end_date'),
            // 生徒を選んでいない行は無視する
            'adjustments' => array_filter(
                (array) $this->input('adjustments', []),
                fn ($row) => is_array($row) && filled($row['student_id'] ?? null),
            ),
            // 教師コピー：画面に出ていた教師（listed）のうち、チェック（copy）を外した教師のID
            // （画面に出ていなかった教師は、ここに入らないので何も変わらない）
            'teachers_off' => collect((array) $this->input('teachers', []))
                ->filter(fn ($row) => is_array($row) && ! empty($row['listed']) && empty($row['copy']))
                ->keys()
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
            'classes' => $rows('classes'),
            'subjects' => $rows('subjects'),
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $maxGrade = Department::maxYears();
        $from = $this->from();

        $rules = [
            'year' => ['required', 'integer', 'between:2000,2100', 'unique:academic_years,year'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'adjustments' => ['array'],
            // 対象の生徒だけ。同じ生徒を2行に書けない
            'adjustments.*.student_id' => ['required', 'integer', 'distinct', Rule::in($this->targets()->pluck('student_id')->all())],
            'adjustments.*.action' => ['required', Rule::in(['repeat', 'withdraw'])],
            'adjustments.*.grade' => ['nullable', 'integer', "between:1,{$maxGrade}"], // 退学のときは送られてこない
            'teachers_off' => ['array', 'max:5000'],
            'teachers_off.*' => ['integer'],
            'classes' => ['array', 'max:200'],
            'classes.*.name' => ['required', 'string', 'max:50', 'distinct:strict,ignore_case'], // 同じ年度に同じ名前のクラスは作れない
            'classes.*.grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            'classes.*.classroom_id' => ['nullable', 'integer', 'exists:classrooms,id'], // 「未設定」なら空 → null
            'subjects' => ['array', 'max:500'],
            'subjects.*.name' => ['required', 'string', 'max:100'],
            'subjects.*.grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            'subjects.*.rooms_by_class' => ['sometimes', 'boolean'], // コピー元の値（「追加」した行にはない）
        ];

        // 期間は、前の年度と重ならないようにする
        if ($from !== null) {
            $rules['start_date'][] = 'after:'.$from->end_date->toDateString();
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'year.unique' => ':input年度は既に登録されています。',
            'start_date.after' => '開始日は、前の年度の終了日より後にしてください。',
            'end_date.after' => '終了日は、開始日より後にしてください。',
            'adjustments.*.student_id.distinct' => '個別調整に同じ生徒が2回入っています。',
            'adjustments.*.student_id.in' => '個別調整に、進級の対象ではない生徒が入っています。',
            'classes.*.name.required' => ':position行目のクラス名を入力してください（コピーしない行は、チェックを外してください）。',
            'classes.*.name.distinct' => ':position行目のクラス名「:input」が重複しています。',
            'subjects.*.name.required' => ':position行目の授業名を入力してください（コピーしない行は、チェックを外してください）。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'year' => '新年度',
            'start_date' => '開始日',
            'end_date' => '終了日',
            'adjustments.*.student_id' => '個別調整の生徒',
            'adjustments.*.action' => '個別調整の処理',
            'adjustments.*.grade' => '個別調整の進級学年',
            'teachers_off' => '教師コピー',
            'teachers_off.*' => '教師コピー',
            'classes.*.name' => ':position行目のクラス名',
            'classes.*.grade' => ':position行目のクラスの学年',
            'classes.*.classroom_id' => ':position行目のクラスのホームルームの教室',
            'subjects.*.name' => ':position行目の授業名',
            'subjects.*.grade' => ':position行目の授業の学年',
        ];
    }

    /** @return array{year: int, start_date: string, end_date: string} 登録する年度（academic_years の列。チェックを通った値） */
    public function yearAttributes(): array
    {
        $data = $this->safe();

        return [
            'year' => $data->integer('year'),
            'start_date' => $data->string('start_date')->toString(),
            'end_date' => $data->string('end_date')->toString(),
        ];
    }

    /**
     * 個別調整（生徒ID => 処理と、留年のときの次の年度の学年。学年の指定がなければ null）
     *
     * @return array<int, array{action: string, grade: int|null}>
     */
    public function adjustments(): array
    {
        $adjustments = [];
        foreach ($this->validatedRows('adjustments') as $row) {
            $action = $row['action'] ?? null;
            if (is_string($action)) {
                $adjustments[self::toInt($row['student_id'] ?? null)] = ['action' => $action, 'grade' => self::toIntOrNull($row['grade'] ?? null)];
            }
        }

        return $adjustments;
    }

    /** @return list<int> 「教師コピー」のチェックを外した教師の ID */
    public function teachersOff(): array
    {
        return array_values(array_map(self::toInt(...), (array) $this->safe()->input('teachers_off', [])));
    }

    /** @return list<array{name: string, grade: int, classroom_id: int|null}> 新しい年度のクラス */
    public function classRows(): array
    {
        return array_map(static fn (array $row): array => [
            'name' => self::toText($row['name'] ?? null),
            'grade' => self::toInt($row['grade'] ?? null),
            'classroom_id' => self::toIntOrNull($row['classroom_id'] ?? null),
        ], $this->validatedRows('classes'));
    }

    /** @return list<array{name: string, grade: int, rooms_by_class?: bool}> 新しい年度の授業（rooms_by_class は、コピー元がある行だけ。なければ列の既定値） */
    public function subjectRows(): array
    {
        return array_map(static fn (array $row): array => [
            'name' => self::toText($row['name'] ?? null),
            'grade' => self::toInt($row['grade'] ?? null),
            ...(isset($row['rooms_by_class']) ? ['rooms_by_class' => (bool) $row['rooms_by_class']] : []),
        ], $this->validatedRows('subjects'));
    }

    /** @return list<array<array-key, mixed>> 表の行（チェックを通った値だけ） */
    private function validatedRows(string $key): array
    {
        return array_values(array_filter((array) $this->safe()->input($key, []), is_array(...)));
    }

    // チェックを通った値（integer・string のルール）を、型の決まった値にする
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function toIntOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function toText(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    // コピー元の年度（いちばん新しい年度。最初の年度を作るときは null）
    public function from(): ?AcademicYear
    {
        if (! $this->fromResolved) {
            $this->resolvedFrom = AcademicYear::newest();
            $this->fromResolved = true;
        }

        return $this->resolvedFrom;
    }

    /** @return Collection<int, Enrollment> 進級の対象（コピー元の年度の在籍のうち、年度末の結果がまだ決まっていないもの） */
    public function targets(): Collection
    {
        return $this->resolvedTargets ??= $this->from()?->promotionTargets() ?? new Collection;
    }
}
