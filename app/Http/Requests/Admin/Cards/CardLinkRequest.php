<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Cards;

// 生徒が決まっていない入校証に、生徒を登録する（Admin\CardMatchController::link）
//   使用停止中の入校証・停止中の生徒かは、コントローラーで続けて確かめる（返す JSON の文が違うため）
class CardLinkRequest extends CardTouchRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'idm' => self::IDM_RULE,
            'student_id' => ['required', 'integer', 'exists:students,id'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::IDM_MESSAGES + [
            'student_id.required' => '生徒を選んでください。',
            'student_id.exists' => '選んだ生徒が見つかりません。',
        ];
    }

    // 選んだ生徒の ID
    public function studentId(): int
    {
        return $this->integer('student_id');
    }
}
