<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use App\Actions\Checkin\FaceSubmission;
use App\Http\Requests\Concerns\NormalizesEmbedding;
use App\Http\Requests\Concerns\ReadsCheckinMeta;
use App\Models\StudentCard;
use App\Models\Teacher;
use App\Services\SchoolPeriods;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 先生の受付の顔認証（Teacher\CheckinController::store）に送られてくる値のチェック
//   教室のカメラの CameraCheckinRequest と同じ項目に、何限の出席か（period）が加わる
//   担当の授業かは、ルートの ->can('takeAttendance', 'subject') で確かめ済み
//   ここで確かめる時限は「学校の時限の設定（config/school.php の periods）にある時限か」だけ
//   その日のその時限にこの授業があるかは、コントローラで判定に使う時刻（$occurred->at）の日で確かめる（CheckinController::gate()）
//   （ここで今日の時間割と比べて 422 にすると、端末にためておいた受付が送り直されずに捨てられてしまうため）
class TeacherCheckinRequest extends FormRequest
{
    use NormalizesEmbedding; // unitEmbedding()（特徴量の形は、入力のチェックのあとで確かめる）
    use ReadsCheckinMeta; // requestId()・capturedAt()・challengeNonce()・challengeAction()

    public function authorize(): bool
    {
        return $this->user('teacher') instanceof Teacher;
    }

    /** @return array<string, list<mixed>> */
    public function rules(SchoolPeriods $periods): array
    {
        return [
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],             // 中身（次元数・数値か）は passedValidation()（NormalizesEmbedding）で確かめる
            'real' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：本物の顔らしさ（Human の antispoof）
            'live' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：生きた顔らしさ（Human の liveness）
            // 何限の出席か（受付画面の URL の ?period= で送られてくる。学校の時限の設定にある時限だけ）
            'period' => ['required', 'integer', Rule::in(array_keys($periods->periods))],
            'idm' => ['nullable', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            ...$this->checkinMetaRules(),
            ...$this->challengeRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
            // 時限の設定にない時限（URL を書き換えた・時限の設定を減らした）。送り直しても通らないので、画面を開き直してもらう
            'period.in' => 'この時限は、学校の時限の設定にありません。ページを再読み込みしてください。',
            // なりすまし対策の値がない（なりすまし対策を入れる前の古い画面から送られた）
            'real.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'live.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            ...$this->checkinMetaMessages(),
        ];
    }

    // 何限の出席か
    public function period(): int
    {
        return $this->integer('period');
    }

    // 入校証の IDm（大文字の16進数にそろえたもの）。入校証を使わない受付なら null
    public function idm(): ?string
    {
        return $this->filled('idm') ? StudentCard::normalizeIdm($this->string('idm')->toString()) : null;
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
