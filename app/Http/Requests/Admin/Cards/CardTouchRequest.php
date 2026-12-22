<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Cards;

use App\Models\StudentCard;
use Illuminate\Foundation\Http\FormRequest;

// 入校証の照合・登録の画面で、入校証がタッチされたとき（Admin\CardMatchController::touch）
//   IDm のルールとエラーの文は、生徒の登録（CardLinkRequest）と共通
class CardTouchRequest extends FormRequest
{
    // IDm のルール（16桁の16進数）
    public const IDM_RULE = ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN];

    public const IDM_MESSAGES = [
        'idm.required' => 'IDm が送信されていません。',
        'idm.regex' => 'IDm の形式が正しくありません（16桁の16進数である必要があります）。',
    ];

    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['idm' => self::IDM_RULE];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::IDM_MESSAGES;
    }

    // 入校証の IDm（大文字の16進数にそろえたもの）
    public function idm(): string
    {
        return (string) StudentCard::normalizeIdm($this->string('idm')->toString());
    }
}
