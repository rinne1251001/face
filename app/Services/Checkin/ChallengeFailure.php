<?php

declare(strict_types=1);

namespace App\Services\Checkin;

// 使い捨ての値（ChallengeIssuer）を確かめて、だめだった理由
enum ChallengeFailure: string
{
    case Missing = 'missing';          // 送られてこなかった（古い画面）
    case Unknown = 'unknown';          // 発行していない値・ほかの端末に発行した値
    case WrongAction = 'wrong_action'; // 求めた動作と違う
    case Expired = 'expired';          // 期限の外で撮った顔
    case Used = 'used';                // 別の受付で使われた

    public function message(): string
    {
        return match ($this) {
            self::Missing => '画面が古いため受け付けできません。ページを再読み込みしてください。',
            self::Unknown, self::Expired => '確認の有効期限が切れました。もう一度お願いします。',
            self::WrongAction => '確認の動作が違いました。案内のとおりに顔を動かしてください。',
            self::Used => 'この確認はすでに使われています。もう一度お願いします。',
        };
    }
}
