<?php

declare(strict_types=1);

namespace App\Enums;

// 教室のカメラの受付の方法（face-checkin.js の mode と同じ値。cameras.checkin_mode に入る）
enum CheckinMode: string
{
    case CardFace = 'card_face'; // 入校証をかざしてから顔認証（ふだんの受付）
    case Face = 'face';          // 顔認証だけ
    case Card = 'card';          // 入校証だけ（顔認証なし）

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $mode): string => $mode->value, self::cases());
    }
}
