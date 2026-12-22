<?php

declare(strict_types=1);

namespace App\Http\Requests\Camera;

use App\Enums\CheckinMode;
use App\Models\Camera;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 教室のカメラの受付の一時停止・再開と、受付の方法の切り替え（Camera\MatchController::mode）
//   パスワードの確かめ（CameraUnlock）は、コントローラーでこのチェックのあとにする（以前と同じ順）
class CameraModeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('camera') instanceof Camera;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['pause', 'resume', ...CheckinMode::values()])],
        ];
    }

    // pause・resume、または受付の方法（CheckinMode の値）
    public function action(): string
    {
        return $this->string('action')->toString();
    }
}
