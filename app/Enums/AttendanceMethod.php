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
    // 出席URL（App\Models\RemoteLink）：生徒が自分の端末で、学籍番号とキーワードを入れてから顔認証した
    //   在宅でも教室でも使うので、場所ではなく「URL」と出す。顔認証は生徒の端末でするので、教室のカメラ・先生の端末とは一覧で区別する
    case Url = 'url';

    public function label(): string
    {
        return match ($this) {
            self::Face => '顔認証',
            self::CardFace => '入校証＋顔認証',
            self::Card => '入校証のみ',
            self::Manual => '手動',
            self::Url => 'URL',
        };
    }

    public function isVerifiedByFace(): bool
    {
        return $this === self::Face || $this === self::CardFace || $this === self::Url;
    }
}
