<?php

declare(strict_types=1);

namespace App\Enums;

enum AttendanceMethod: string
{
    case Face = 'face';
    case CardFace = 'card_face';
    case Card = 'card';     // 顔認証なし。本人確認が弱いので一覧で区別する
    case Manual = 'manual';

    public function isVerifiedByFace(): bool
    {
        return $this === self::Face || $this === self::CardFace;
    }
}