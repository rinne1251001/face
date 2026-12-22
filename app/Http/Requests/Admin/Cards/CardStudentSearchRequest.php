<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Cards;

use Illuminate\Foundation\Http\FormRequest;

// 入校証に登録する生徒を、名前・フリガナ・学籍番号で探す（Admin\CardMatchController::students）
//   生徒の名前を URL やアクセスログに残さないよう、検索語は POST の本文で受け取る
class CardStudentSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['q' => ['required', 'string', 'max:50']];
    }

    // 検索語（前後の空白は除く）
    public function keyword(): string
    {
        return trim($this->string('q')->toString());
    }
}
