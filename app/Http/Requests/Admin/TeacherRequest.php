<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Requests\Concerns\ReadsIds;
use App\Models\AcademicYear;
use App\Models\Teacher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 教師の登録・編集（Admin\TeacherController の store・update）。編集のときは、ルートの {teacher}
//   受け持ちクラス・担当授業は、?year= の年度（なければ今年度）の分だけ
//   パスワードは、編集で空欄なら変えない
class TeacherRequest extends FormRequest
{
    use ReadsIds;         // validatedIds()
    use UsesAcademicYear; // findYear()

    private ?AcademicYear $resolvedYear = null;

    private bool $yearResolved = false;

    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $yearId = $this->year()?->id;

        return [
            'name' => ['required', 'string', 'max:100'],
            'login_id' => [
                'required',
                'string',
                'max:50',
                'regex:/^[a-zA-Z0-9_-]+$/',
                Rule::unique('teachers')->ignore($this->editing()),
            ],
            // 新規登録では必須。編集では空欄なら今のパスワードのまま
            // 確認欄（password_confirmation）と同じでなければ断る（打ち間違えたまま保存しないように）
            'password' => [$this->editing() !== null ? 'nullable' : 'required', 'required_with:password_confirmation', 'string', 'min:8', 'max:100', 'confirmed'],
            'class_ids' => ['nullable', 'array'],             // 受け持ちクラスは0個でもよい
            // その年度のクラス・授業だけ
            'class_ids.*' => ['integer', 'distinct', Rule::exists('school_classes', 'id')->where('academic_year_id', $yearId)],
            'subject_ids' => ['nullable', 'array'],           // 担当授業も0個でもよい（あとから授業の画面でも設定できる）
            'subject_ids.*' => ['integer', 'distinct', Rule::exists('subjects', 'id')->where('academic_year_id', $yearId)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'login_id.regex' => 'ログインIDは半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください（空白や全角文字は使えません）。',
            'password.required_with' => 'パスワードを変えるときは、パスワードと確認の2つとも入力してください。',
            'password.confirmed' => 'パスワードと、確認のためのパスワードが一致しません。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'class_ids.*' => '受け持ちクラス',
            'subject_ids.*' => '担当授業',
        ];
    }

    // 受け持ちクラス・担当授業を入れ替える年度（?year= の年度。なければ今年度。年度が1つもなければ null）
    public function year(): ?AcademicYear
    {
        if (! $this->yearResolved) {
            $this->resolvedYear = $this->findYear($this);
            $this->yearResolved = true;
        }

        return $this->resolvedYear;
    }

    /**
     * 保存する値（teachers の列）。パスワードが空欄なら入れない（今のまま）
     *   can_login … ログインできるか（チェックを外すと、ログイン中の教師も次の操作でログアウトになる）
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        $data = $this->safe(['name', 'login_id', 'password']);
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        return $data + ['can_login' => $this->boolean('can_login')];
    }

    /** @return list<int> 受け持ちクラス（1つもチェックしていなければ送られてこないので、空の配列） */
    public function classIds(): array
    {
        return $this->validatedIds('class_ids');
    }

    /** @return list<int> 担当授業 */
    public function subjectIds(): array
    {
        return $this->validatedIds('subject_ids');
    }

    private function editing(): ?Teacher
    {
        $teacher = $this->route('teacher');

        return $teacher instanceof Teacher ? $teacher : null;
    }
}
