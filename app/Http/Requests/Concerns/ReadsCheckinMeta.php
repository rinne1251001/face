<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Services\Checkin\CheckinTime;

/**
 * 受付の FormRequest に共通の値（CameraCheckinRequest・TeacherCardRequest・TeacherCheckinRequest）
 *   request_id   … 再送を見分けるキー（端末が作る UUID。送り直しでも同じ値）。必須
 *                  サーバーで作ると送り直しのたびに別の値になり、再送が同じ使い捨ての値で「使用済み」と断られたり、
 *                  タッチの記録が重なったりするため、送られてこない古い画面には「再読み込み」を返す
 *   captured_at  … かざした・写した時刻（端末の時計をサーバーに合わせたもの）
 *   sent_at      … この送信を送った時刻（captured_at と同じ時計）。captured_at との差で、端末にたまっていた時間がわかる
 *                  （端末の時計がずれていても正しく出る。CheckinTime::resolve()）
 *   challenge_*  … サーバーが発行した使い捨ての値と、端末が終えたと言う動作（顔認証のときだけ）
 */
trait ReadsCheckinMeta
{
    /** @return array<string, list<mixed>> */
    protected function checkinMetaRules(): array
    {
        return [
            'captured_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT],
            'sent_at' => ['nullable', 'date_format:'.CheckinTime::CLIENT_FORMAT],
            'request_id' => ['required', 'uuid'],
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
            'sent_at.date_format' => '端末の時刻を読み取れませんでした。ページを再読み込みしてください。',
            'request_id.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'request_id.uuid' => '受付のキーが正しくありません。ページを再読み込みしてください。',
        ];
    }

    // 端末が送ってきた captured_at（送られてこなければ null。到着時刻で判定することになる）
    public function capturedAt(): ?string
    {
        return $this->filled('captured_at') ? $this->string('captured_at')->toString() : null;
    }

    // 端末がこの送信を送った時刻（送られてこなければ null。届いた時刻との差で、たまっていた時間を数えることになる）
    public function sentAt(): ?string
    {
        return $this->filled('sent_at') ? $this->string('sent_at')->toString() : null;
    }

    // 再送を見分けるキー（入力のチェックで必須・UUID の形を確かめてある）
    public function requestId(): string
    {
        return $this->string('request_id')->toString();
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
