<?php

declare(strict_types=1);

namespace App\Http\Requests\Remote;

use App\Models\RemoteLink;
use App\Models\Student;
use Illuminate\Foundation\Http\FormRequest;

// 出席URLの1つ目の手順：学籍番号とキーワード（RemoteCheckinController::identify）
//   ログインはいらない（だれのための URL かは、URL の乱数で決まる）。合っているかはコントローラーで確かめる
//   どちらが違っていたかは返さない（「学籍番号かキーワードが違うか、この授業の受講者ではありません」の1つだけ）
//   長さの上限は、保存している列の長さ（学籍番号 Student::NUMBER_MAX・キーワード RemoteLink::KEYWORD_MAX）
//     学籍番号は、全角を半角にそろえてから確かめる（prepareForValidation()。スマホで全角のまま入れても通るように）
class RemoteIdentifyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    // 全角の英数字・空白は半角にして、前後の空白を除く（入力のチェックの前）
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('student_number'))) {
            $this->merge(['student_number' => self::normalizeNumber($this->string('student_number')->toString())]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'student_number' => ['required', 'string', 'max:'.Student::NUMBER_MAX],
            'keyword' => ['required', 'string', 'max:'.RemoteLink::KEYWORD_MAX],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'student_number' => '学籍番号',
            'keyword' => 'キーワード',
        ];
    }

    // 学籍番号（全角・半角をそろえたもの）
    public function studentNumber(): string
    {
        return $this->string('student_number')->toString();
    }

    // キーワード（そろえ方は、出席URLの側で決める。RemoteLink::keywordMatches()）
    public function keyword(): string
    {
        return $this->string('keyword')->toString();
    }

    // 全角の英数字・空白を半角にして、前後の空白を除く（回数制限の数え方でも同じそろえ方を使う。AppServiceProvider）
    public static function normalizeNumber(string $number): string
    {
        return trim(mb_convert_kana($number, 'as'));
    }
}
