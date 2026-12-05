<?php

declare(strict_types=1);

namespace App\Enums;

// 出席の記録の方法（attendances.method に入る値）
enum AttendanceMethod: string
{
    case Face = 'face';
    case CardFace = 'card_face';
    case Card = 'card';     // 顔認証なし。本人確認が弱いので一覧で区別する
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Face => '顔認証',
            self::CardFace => '入校証＋顔認証',
            self::Card => '入校証のみ',
            self::Manual => '手動',
        };
    }

    public function isVerifiedByFace(): bool
    {
        return $this === self::Face || $this === self::CardFace;
    }
}