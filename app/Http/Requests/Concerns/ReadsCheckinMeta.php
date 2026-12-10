<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Services\Checkin\CheckinTime;
use Illuminate\Support\Str;

/**
 * 受付の FormRequest に共通の値（CameraCheckinRequest・TeacherCardRequest・TeacherCheckinRequest）
 *   request_id   … 再送を見分けるキー（端末が作る UUID。送り直しでも同じ値）
 *   captured_at  … かざした・写した時刻（端末の時計をサーバーに合わせたもの）
 *   challenge_*  … サーバーが発行した使い捨ての値と、端末が終えたと言う動作（顔認証のときだけ）
 */
trait ReadsCheckinMeta
{
    // request_id が送られてこなかったときに、サーバーで作った値（1回のリクエストの中では同じ値を返す）
    private ?string $resolvedRequestId = null;

    /** @return array<string, list<mixed>> */
    protected function checkinMetaRules(): array
    {
        return [
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT],
            'request_id' => ['nullable', 'uuid'], // 送られてこなければ requestId() で作る
        ];
    }

    /** @return array<string, list<mixed>> */
    protected function challengeRules(): array
    {
        return [
            'challenge_nonce' => ['nullable', 'string', 'size:64', 'regex:/^[0-9a-f]+$/'],
            'challenge_action' => ['nullable', 'string', 'max:20'],
        ];
    }

    /** @return array<string, string> */
    protected function checkinMetaMessages(): array
    {
        return [
            'captured_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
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

    public function challengeNonce(): ?string
    {
        return $this->filled('challenge_nonce') ? $this->string('challenge_nonce')->toString() : null;
    }

    public function challengeAction(): ?string
    {
        return $this->filled('challenge_action') ? $this->string('challenge_action')->toString() : null;
    }
}