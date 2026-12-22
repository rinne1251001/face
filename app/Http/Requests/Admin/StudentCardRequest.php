<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\StudentCard;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 入校証の登録・編集（Admin\StudentCardController の store・update）。編集のときは、ルートの {card}
class StudentCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    // IDm は、保存するときと同じ形（大文字の16進数。空白・コロン・ハイフンは除く）にそろえてからチェックする
    protected function prepareForValidation(): void
    {
        $idm = $this->input('idm');
        $this->merge(['idm' => StudentCard::normalizeIdm(is_string($idm) ? $idm : null)]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $card = $this->route('card');
        $ownerId = $card instanceof StudentCard ? $card->student_id : null; // 編集のときの、今の持ち主

        return [
            // 生徒は空（まだ決まっていない）でもよい。選ぶなら、停止中でない生徒だけ（照合・登録の画面・フォームの選択肢と同じ）
            //   編集で、今の持ち主のままなら、停止中（卒業生など）でもよい（持ち主を変えずに、IDm や有効かどうかだけを直せるように）
            'student_id' => ['nullable', 'integer', Rule::exists('students', 'id')->where(fn (QueryBuilder $query) => $query
                ->where('is_active', true)
                ->when($ownerId !== null, fn (QueryBuilder $query) => $query->orWhere('id', $ownerId)))],
            'idm' => [
                'required',
                'string',
                'regex:'.StudentCard::IDM_PATTERN, // 16桁の16進数
                // 同じ IDm の入校証がないか（IDm は暗号化して保存しているので、検索用の値で比べる）
                function (string $attribute, mixed $value, Closure $fail) use ($card): void {
                    $same = StudentCard::query()->forIdm(is_string($value) ? $value : '')->when($card instanceof StudentCard, fn (Builder $query) => $query->whereKeyNot($card));
                    if ($same->exists()) {
                        $fail('この IDm の入校証は、既に登録されています。');
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'student_id.exists' => '停止中の生徒には、入校証を登録できません。',
            'idm.regex' => 'IDm は16桁の16進数（0〜9・A〜F）で入力してください。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'student_id' => '生徒',
            'idm' => 'IDm',
        ];
    }

    /**
     * 保存する値（student_cards の列）
     *   is_active … チェックボックスは、外すと送られてこないので、送られてこなければ「停止」にする
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return $this->safe(['student_id', 'idm']) + ['is_active' => $this->boolean('is_active')];
    }
}
