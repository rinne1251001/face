<?php

declare(strict_types=1);

namespace App\Http\Requests\Remote;

use App\Actions\Checkin\FaceSubmission;
use App\Http\Requests\Concerns\NormalizesEmbedding;
use App\Http\Requests\Concerns\ReadsCheckinMeta;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 出席URLの2つ目の手順：顔認証（RemoteCheckinController::store）
//   先生の受付・教室のカメラの受付（TeacherCheckinRequest・CameraCheckinRequest）と同じ顔の値を送る
//   だれの顔かは、1つ目の手順（学籍番号とキーワード）でセッションに入れた生徒。ここでは送らせない（書き換えられないように）
//   出席の判定は、サーバーに届いた時刻でする（生徒の端末の時計は使わない）ので、captured_at は送られてきても使わない
//   device_id … ブラウザが localStorage に持つ乱数（端末ID。remote-checkin.js）。同じ端末から何人も記録したかを見るのに使う
//               保存するのは、出席URLごとの HMAC だけ（clientInfo() の device_hash。端末ID そのものは残さない）
//               端末ID は生徒の端末が作る値なので、書き換えればごまかせる。「友達のスマホで代わりに記録する」を見つけるためのもの
class RemoteCheckinRequest extends FormRequest
{
    use NormalizesEmbedding; // unitEmbedding()（特徴量の形は、入力のチェックのあとで確かめる）
    use ReadsCheckinMeta; // requestId()・challengeNonce()・challengeAction()

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'model_version' => ['required', 'string', Rule::in([config('face.model_version')])],
            'embedding' => ['required', 'array'],             // 中身（次元数・数値か）は passedValidation()（NormalizesEmbedding）で確かめる
            'real' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：本物の顔らしさ（Human の antispoof）
            'live' => ['required', 'numeric', 'between:0,1'], // なりすまし対策：生きた顔らしさ（Human の liveness）
            'device_id' => ['nullable', 'uuid'],
            ...$this->checkinMetaRules(),
            ...$this->challengeRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'model_version.in' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'real.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            'live.required' => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            ...$this->checkinMetaMessages(),
        ];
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

    /**
     * 照合ログに残す、送ってきた端末の情報（監査のため。ブラウザは先頭の 255 文字だけ）
     *   device_hash … 端末ID を、出席URLごとに HMAC にしたもの（出席URLが違えば、同じ端末でも別の値になる。送られてこなければ null）
     *                 鍵は APP_KEY（鍵を知らなければ、端末ID から値を作れない）
     *
     * @return array{ip_address: string|null, user_agent: string|null, device_hash: string|null}
     */
    public function clientInfo(int $remoteLinkId): array
    {
        $userAgent = $this->userAgent();
        $deviceId = $this->filled('device_id') ? strtolower($this->string('device_id')->toString()) : null;

        return [
            'ip_address' => $this->ip(),
            'user_agent' => $userAgent === null || $userAgent === '' ? null : mb_substr($userAgent, 0, 255),
            'device_hash' => $deviceId === null ? null : hash_hmac('sha256', "remote-device|{$remoteLinkId}|{$deviceId}", config()->string('app.key')),
        ];
    }
}
