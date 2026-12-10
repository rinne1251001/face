<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

/**
 * 端末から届いた顔認証の値（検証済み）。CameraCheckinRequest・TeacherCheckinRequest の faceSubmission() が作る。
 */
final readonly class FaceSubmission
{
    /**
     * @param  mixed  $embedding  特徴量（形のチェックは FaceVector::normalize() がする）
     * @param  float  $real  本物の顔らしさ（Human の antispoof。0〜1）
     * @param  float  $live  生きた顔らしさ（Human の liveness。0〜1）
     * @param  string  $requestId  再送を見分けるキー（UUID）
     * @param  string|null  $challengeNonce  サーバーが発行した使い捨ての値（ChallengeIssuer）
     * @param  string|null  $challengeAction  端末が終えたと言う動作（turn_left など）
     */
    public function __construct(
        public mixed $embedding,
        public float $real,
        public float $live,
        public string $modelVersion,
        public string $requestId,
        public ?string $challengeNonce = null,
        public ?string $challengeAction = null,
    ) {}
}