<?php

declare(strict_types=1);

namespace App\Http\Requests\Camera;

use App\Actions\Checkin\FaceSubmission;
use App\Models\Camera;
use App\Models\StudentCard;
use App\Services\Checkin\CheckinTime;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

// 教室のカメラの顔認証（Camera\MatchController::store）に送られてくる値のチェック
class CameraCheckinRequest extends FormRequest
{
    // request_id が送られてこなかったときに、サーバーで作った値（1回のリクエストの中では同じ値を返す）
    private ?string $resolvedRequestId = null;

    public function authorize(): bool
    {
        return $this->user('camera') instanceof Camera;
    }

    // チェックの前に、IDm を「大文字の16進数16桁」にそろえる（リーダーによって小文字・空白・コロン入りで届くことがあるため）
    protected function prepareForValidation(): void
    {
        $idm = $this->input('idm');
        if (is_string($idm)) {
            $this->merge(['idm' => StudentCard::normalizeIdm($idm)]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],           // 中身（次元数・数値か）は FaceVector::normalize() で確かめる
            'idm' => ['nullable', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT], // かざした・写した時刻（端末の時計をサーバーに合わせたもの）
            'request_id' => ['nullable', 'uuid'],           // 再送を見分けるキー（送られてこなければ requestId() で作る）
            'real' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：本物の顔らしさ（Human の antispoof）
            'live' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：生きた顔らしさ（Human の liveness）
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'model_version.in' => 'モデルのバージョンがサーバー設定と一致しません。',
            'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
            'captured_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
            'real.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'live.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
        ];
    }

    // 端末が送ってきた captured_at（送られてこなければ null。到着時刻で判定することになる）
    public function capturedAt(): ?string
    {
        return $this->filled('captured_at') ? $this->string('captured_at')->toString() : null;
    }

    // 再送を見分けるキー。端末が送ってこなければ、このリクエストだけの値を作る（その場合、再送は見分けられない）
    public function requestId(): string
    {
        return $this->resolvedRequestId ??= $this->filled('request_id')
            ? $this->string('request_id')->toString()
            : (string) Str::uuid();
    }

    public function camera(): Camera
    {
        $camera = $this->user('camera');
        if (! $camera instanceof Camera) {
            throw new AuthenticationException();
        }

        return $camera;
    }

    // 顔認証の値をまとめて渡す（MatchFace が使う）
    public function faceSubmission(): FaceSubmission
    {
        return new FaceSubmission(
            embedding: $this->input('embedding'),
            real: $this->float('real'),
            live: $this->float('live'),
            modelVersion: $this->string('model_version')->toString(),
            requestId: $this->requestId(),
        );
    }
}