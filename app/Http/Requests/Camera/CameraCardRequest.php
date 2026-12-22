<?php

declare(strict_types=1);

namespace App\Http\Requests\Camera;

use App\Http\Requests\Concerns\ReadsCheckinMeta;
use App\Models\Camera;
use App\Models\StudentCard;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;

// 教室のカメラで入校証がかざされたとき（Camera\MatchController::card）に送られてくる値のチェック
//   先生の受付の TeacherCardRequest と同じ項目（時限は送られてこない。どの授業かは、時刻と教室で決まる）
//   request_id・captured_at のルールとエラーの文は、ほかの受付と共通の ReadsCheckinMeta
class CameraCardRequest extends FormRequest
{
    use ReadsCheckinMeta; // requestId()・capturedAt()

    public function authorize(): bool
    {
        return $this->user('camera') instanceof Camera;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            ...$this->checkinMetaRules(), // captured_at（入校証をかざした時刻）・request_id
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'idm.required' => '入校証を読み取れませんでした。もう一度かざしてください。',
            'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
            ...$this->checkinMetaMessages(),
        ];
    }

    // 入校証の IDm（大文字の16進数にそろえたもの）
    public function idm(): string
    {
        return StudentCard::normalizeIdm($this->string('idm')->toString()) ?? ''; // 検証済みなので空にはならない
    }

    public function camera(): Camera
    {
        $camera = $this->user('camera');
        if (! $camera instanceof Camera) {
            throw new AuthenticationException;
        }

        return $camera;
    }
}
