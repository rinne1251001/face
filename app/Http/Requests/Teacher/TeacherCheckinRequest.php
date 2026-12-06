<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use App\Actions\Checkin\FaceSubmission;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// 先生の受付の顔認証（Teacher\CheckinController::store）に送られてくる値のチェック
//   教室のカメラの CameraCheckinRequest と同じ項目に、何限の出席か（period）が加わる
//   担当の授業かは、ルートの ->can('takeAttendance', 'subject') で確かめ済み
class TeacherCheckinRequest extends FormRequest
{
    // request_id が送られてこなかったときに、サーバーで作った値（1回のリクエストの中では同じ値を返す）
    private ?string $resolvedRequestId = null;

    public function authorize(): bool
    {
        return $this->user('teacher') instanceof Teacher;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],             // 中身（次元数・数値か）は FaceVector::normalize() で確かめる
            'real' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：本物の顔らしさ（Human の antispoof）
            'live' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：生きた顔らしさ（Human の liveness）
            // 何限の出席か（受付画面の URL の ?period= で送られてくる。今日この授業がある時限だけ）
            'period' => ['required', 'integer', Rule::in($this->subject()->periodsOn(CarbonImmutable::now()->startOfDay()))],
            'idm' => ['nullable', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT], // かざした・写した時刻（端末の時計をサーバーに合わせたもの）
            'request_id' => ['nullable', 'uuid'],             // 再送を見分けるキー（送られてこなければ requestId() で作る）
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
            // 今日この時限にこの授業がない（祝日・休校・日曜・授業の期間の外・過去の年度の授業・全クラスが授業変更でやめた時限）
            'period.in' => '今日のこの時限に、この授業はありません。出席は記録できません。',
            'captured_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
            // なりすまし対策の値がない（なりすまし対策を入れる前の古い画面から送られた）
            'real.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'live.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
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

    // URL の {subject}（ルートモデル結合で Subject になっている）
    private function subject(): Subject
    {
        $subject = $this->route('subject');
        if (! $subject instanceof Subject) {
            throw new NotFoundHttpException();
        }

        return $subject;
    }
}