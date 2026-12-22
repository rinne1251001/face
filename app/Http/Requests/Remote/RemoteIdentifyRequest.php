<?php

declare(strict_types=1);

namespace App\Http\Requests\Remote;

use Illuminate\Foundation\Http\FormRequest;

// 出席URLの1つ目の手順：学籍番号とキーワード（RemoteCheckinController::identify）
//   ログインはいらない（だれのための URL かは、URL の乱数で決まる）。合っているかはコントローラーで確かめる
//   どちらが違っていたかは返さない（「学籍番号かキーワードが違います」の1つだけ）
class RemoteIdentifyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'student_number' => ['required', 'string', 'max:50'],
            'keyword' => ['required', 'string', 'max:100'],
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

    // 学籍番号（全角の英数字・空白は半角にして、前後の空白を除く。スマホで全角のまま入れても通るように）
    public function studentNumber(): string
    {
        return trim(mb_convert_kana($this->string('student_number')->toString(), 'as'));
    }

    // キーワード（そろえ方は、出席URLの側で決める。RemoteLink::keywordMatches()）
    public function keyword(): string
    {
        return $this->string('keyword')->toString();
    }
}