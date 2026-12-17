<?php

declare(strict_types=1);

namespace App\Http\Requests\Camera;

use App\Actions\Checkin\FaceSubmission;
use App\Http\Requests\Concerns\NormalizesEmbedding;
use App\Http\Requests\Concerns\ReadsCheckinMeta;
use App\Models\Camera;
use App\Models\StudentCard;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 教室のカメラの顔認証（Camera\MatchController::store）に送られてくる値のチェック
class CameraCheckinRequest extends FormRequest
{
    use NormalizesEmbedding; // unitEmbedding()（特徴量の形は、入力のチェックのあとで確かめる）
    use ReadsCheckinMeta; // requestId()・capturedAt()・challengeNonce()・challengeAction()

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
            'embedding' => ['required', 'array'],           // 中身（次元数・数値か）は passedValidation()（NormalizesEmbedding）で確かめる
            'idm' => ['nullable', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            'real' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：本物の顔らしさ（Human の antispoof）
            'live' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：生きた顔らしさ（Human の liveness）
            ...$this->checkinMetaRules(),
            ...$this->challengeRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'model_version.in' => 'モデルのバージョンがサーバー設定と一致しません。',
            'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
            'real.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'live.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            ...$this->checkinMetaMessages(),
        ];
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
            embedding: $this->unitEmbedding(),
            real: $this->float('real'),
            live: $this->float('live'),
            modelVersion: $this->string('model_version')->toString(),
            requestId: $this->requestId(),
            challengeNonce: $this->challengeNonce(),
            challengeAction: $this->challengeAction(),
            ip: $this->ip(),
        );
    }
}