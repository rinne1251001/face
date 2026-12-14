<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use App\Models\StudentCard;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// 先生の受付で入校証がかざされたとき（Teacher\CheckinController::card）に送られてくる値のチェック
//   担当の授業かは、ルートの ->can('takeAttendance', 'subject') で確かめ済み
class TeacherCardRequest extends FormRequest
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
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            // 何限の出席か（受付画面の URL の ?period= で送られてくる。今日この授業がある時限だけ）
            'period' => ['required', 'integer', Rule::in($this->subject()->periodsOn(CarbonImmutable::now()->startOfDay()))],
            // 入校証のみの受付か（受付画面で「入校証のみ」に切り替えたときに true が送られてくる）
            'card_only' => ['sometimes', 'boolean'],
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT], // 入校証をかざした時刻（端末の時計をサーバーに合わせたもの）
            'request_id' => ['nullable', 'uuid'],                                    // 再送を見分けるキー
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'idm.required' => '入校証を読み取れませんでした。もう一度かざしてください。',
            'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
            // 今日この時限にこの授業がない（祝日・休校・日曜・授業の期間の外・過去の年度の授業・全クラスが授業変更でやめた時限）
            'period.in' => '今日のこの時限に、この授業はありません。出席は記録できません。',
            'captured_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
        ];
    }

    // 何限の出席か
    public function period(): int
    {
        return $this->integer('period');
    }

    // 入校証の IDm（大文字の16進数にそろえたもの）
    public function idm(): string
    {
        return StudentCard::normalizeIdm($this->string('idm')->toString()) ?? ''; // 検証済みなので空にはならない
    }

    // 入校証のみの受付か（顔認証をしないで、かざした時点で記録する）
    public function cardOnly(): bool
    {
        return $this->boolean('card_only');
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