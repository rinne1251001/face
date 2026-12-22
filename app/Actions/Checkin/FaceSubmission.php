<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

/**
 * 端末から届いた顔認証の値（検証済み）。CameraCheckinRequest・TeacherCheckinRequest の faceSubmission() が作る。
 * 特徴量は、FormRequest で形を確かめて長さ1にそろえたもの（NormalizesEmbedding）
 */
final readonly class FaceSubmission
{
    /**
     * @param  list<float>  $embedding  長さ1にそろえた特徴量（FaceVector::normalize() を通したもの）
     * @param  float  $real  本物の顔らしさ（Human の antispoof。0〜1）
     * @param  float  $live  生きた顔らしさ（Human の liveness。0〜1）
     * @param  string  $requestId  再送を見分けるキー（UUID）
     * @param  string|null  $challengeNonce  サーバーが発行した使い捨ての値（ChallengeIssuer）
     * @param  string|null  $challengeAction  端末が終えたと言う動作（turn_left など）
     * @param  string|null  $ip  接続元の IP（受付の監査ログに残す。CheckinAudit）
     */
    public function __construct(
        public array $embedding,
        public float $real,
        public float $live,
        public string $modelVersion,
        public string $requestId,
        public ?string $challengeNonce = null,
        public ?string $challengeAction = null,
        public ?string $ip = null,
    ) {}
}
