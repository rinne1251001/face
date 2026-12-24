<?php

declare(strict_types=1);

namespace App\Enums;

// 出席・遅刻の判定にどの時刻を使ったか（attendances.time_source に入る値）
enum TimeSource: string
{
    case Server = 'server';                // サーバーに届いた時刻（端末の時刻がない・信じられない。届くまでの時間がわかれば、その分だけ戻した時刻）
    case Client = 'client';                // 端末の時刻（届くまでの遅れが許容範囲）
    case ClientDelayed = 'client_delayed'; // 端末の時刻（回線が切れていて、あとから届いた。先生の確認が必要）

    public function label(): string
    {
        return match ($this) {
            self::Server => 'サーバー時刻',
            self::Client => '端末の時刻',
            self::ClientDelayed => '端末の時刻（遅れて届いた）',
        };
    }
}
