<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Requests\Concerns\ReadsIds;
use App\Http\Requests\Concerns\RequiresFormEnd;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Student;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

// 生徒の一括登録（Admin\StudentController::bulkStore）
//   年度は ?year= の年度（なければ今年度。見つからなければ 404）。読み取り専用の年度なら、入力のチェックの前に 403
//   名前も学籍番号も空の行は、チェックの前に取り除く（クラスだけ選ばれている行も無視する）
//   200人まで入れられて、1人5項目なので1000個を超える。最後まで届いていなければ、チェックする前に断る（RequiresFormEnd）
//   エラーの「◯行目」は、取り除いたあとの行の番号（以前と同じ）
class StudentBulkRequest extends FormRequest
{
    use ReadsIds; // validatedIds()
    use RequiresFormEnd; // フォームの最後の印（form_end）がなければ、保存しない
    use UsesAcademicYear; // yearOrFail()・ensureEditable()

    private ?AcademicYear $resolvedYear = null;

    public function authorize(): bool
    {
        $this->ensureEditable($this->year()); // 管理者かは、ルートの auth:admin で確かめ済み

        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['students' => $this->filledRows()]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $year = $this->year();
        $maxGrade = Department::maxYears($this->integer('department_id'));

        $rules = [
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'grade' => ['required', 'integer', "between:1,{$maxGrade}"],
            'students' => ['required', 'array', 'max:200'],
            'students.*.name' => ['required', 'string', 'max:100'],
            'students.*.furigana' => ['required', 'string', 'max:300', 'regex:/^[ァ-ヶー  ]+$/u'],
            // distinct:strict … 表の中での重複チェック（strict がないと "001" と "1" が同じ扱いになる）
            'students.*.student_number' => ['required', 'string', 'max:'.Student::NUMBER_MAX, 'distinct:strict,ignore_case', 'unique:students,student_number'],
            // クラスは未定（空）でもよい。選ぶなら、この年度のクラスだけ
            'students.*.school_class_id' => ['nullable', 'integer', Rule::exists('school_classes', 'id')->where('academic_year_id', $year->id)],
            'subject_ids' => ['nullable', 'array'], // 受講する授業は空でも可
            'subject_ids.*' => ['integer', 'distinct', Rule::exists('subjects', 'id')->where('academic_year_id', $year->id)],
        ];

        // 出席番号は「その行のクラスの中で」重複しないかを見るので、行ごとにルールを作る
        foreach ($this->rows() as $i => $row) {
            $classId = is_numeric($row['school_class_id'] ?? null) ? (int) $row['school_class_id'] : 0; // 未定（空）なら 0
            $rules["students.{$i}.attend_number"] = [
                'nullable', 'string', 'regex:/^[1-9][0-9]{0,2}$/', // 1〜999 の数字（「09」と「9」が別の番号にならないように、先頭の 0 は不可）
                Rule::prohibitedIf($classId === 0), // クラスが未定なら、出席番号も入れられない
                Rule::unique('enrollments', 'attend_number')->where('school_class_id', $classId),
            ];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $messages = [
            'students.required' => '名前と学籍番号を1人分以上入力してください。',
            'students.*.furigana.regex' => ':position行目のフリガナは全角カタカナで入力してください。',
            'students.*.student_number.distinct' => ':position行目の学籍番号「:input」が表の中で重複しています。',
            'students.*.student_number.unique' => ':position行目の学籍番号「:input」は既に登録されています。',
            'grade.between' => '学年は、学科の修業年限（:max年）までで選んでください。',
        ];
        foreach (array_keys($this->rows()) as $i) {
            $line = $i + 1;
            $messages["students.{$i}.attend_number.regex"] = "{$line}行目の出席番号は、1〜999 の数字で入力してください。";
            $messages["students.{$i}.attend_number.prohibited"] = "{$line}行目の出席番号は、クラスを選んでから入力してください。";
            $messages["students.{$i}.attend_number.unique"] = "{$line}行目の出席番号「:input」の生徒は、そのクラスに既にいます。";
        }

        return $messages;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        // :position は「何行目か」（1から数える）に置き換わる
        $attributes = [
            'department_id' => '学科',
            'grade' => '学年',
            'students' => '生徒',
            'students.*.name' => ':position行目の名前',
            'students.*.furigana' => ':position行目のフリガナ',
            'students.*.student_number' => ':position行目の学籍番号',
            'students.*.school_class_id' => ':position行目のクラス',
            'subject_ids' => '受講する授業',
            'subject_ids.*' => '受講する授業',
        ];
        foreach (array_keys($this->rows()) as $i) {
            $attributes["students.{$i}.attend_number"] = ($i + 1).'行目の出席番号';
        }

        return $attributes;
    }

    /**
     * 表の中で、同じクラス・同じ出席番号の行が2つないか（ほかのルールのあとで確かめる）
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $seen = []; // 「クラスID|出席番号」 => 最初に出てきた行の番号
                foreach ($this->rows() as $i => $row) {
                    // 空の行と、文字・数字でない値（配列など。上のルールでエラーになる）は飛ばす
                    if (! is_scalar($row['school_class_id'] ?? null) || ! is_scalar($row['attend_number'] ?? null)
                        || blank($row['school_class_id']) || blank($row['attend_number'])) {
                        continue;
                    }
                    $key = $row['school_class_id'].'|'.$row['attend_number'];
                    if (isset($seen[$key])) {
                        $validator->errors()->add("students.{$i}.attend_number",
                            ($i + 1)."行目の出席番号「{$row['attend_number']}」が、".($seen[$key] + 1).'行目と同じクラスで重複しています。');
                    } else {
                        $seen[$key] = $i;
                    }
                }
            },
        ];
    }

    // 登録する年度（?year= の年度。なければ今年度）
    public function year(): AcademicYear
    {
        return $this->resolvedYear ??= $this->yearOrFail($this);
    }

    /**
     * 登録する行（チェックを通った値。名前も学籍番号も空の行は除いてある）
     *   クラス・出席番号は、未定なら null（空の文字は、ミドルウェアの ConvertEmptyStringsToNull で null になっている）
     *
     * @return list<array{name: string, furigana: string, student_number: string, school_class_id: int|null, attend_number: string|null}>
     */
    public function students(): array
    {
        $rows = [];
        foreach ((array) $this->safe()->input('students', []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $classId = $row['school_class_id'] ?? null;
            $attendNumber = $row['attend_number'] ?? null;
            $rows[] = [
                'name' => self::text($row['name'] ?? null),
                'furigana' => self::text($row['furigana'] ?? null),
                'student_number' => self::text($row['student_number'] ?? null),
                'school_class_id' => is_numeric($classId) ? (int) $classId : null,
                'attend_number' => is_scalar($attendNumber) ? (string) $attendNumber : null,
            ];
        }

        return $rows;
    }

    // チェックを通った文字の値（文字でなければ空。上のルールで文字だと確かめてある）
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return list<int> 全員に付ける受講する授業（同じ授業は1つだけ） */
    public function subjectIds(): array
    {
        return array_values(array_unique($this->validatedIds('subject_ids')));
    }

    /**
     * 送られてきた行（prepareForValidation() で空の行を除いたもの。行の番号は 0 から）
     *
     * @return list<array<mixed>>
     */
    private function rows(): array
    {
        return array_values(array_filter((array) $this->input('students', []), 'is_array'));
    }

    /**
     * 名前も学籍番号も空ではない行（クラスだけ選ばれている行も無視する）
     *
     * @return list<array<mixed>>
     */
    private function filledRows(): array
    {
        return array_values(array_filter(
            (array) $this->input('students', []),
            fn ($row) => is_array($row) && (filled($row['name'] ?? null) || filled($row['student_number'] ?? null)),
        ));
    }
}
