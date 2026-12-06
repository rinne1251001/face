<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

enum FaceMatchStatus: string
{
    case Matched = 'matched';   // 本人と確かめられた（記録へ進む）
    case Mismatch = 'mismatch'; // 入校証の持ち主と一致しなかった
    case Unknown = 'unknown';   // 入校証なしで、登録済みの生徒と一致しなかった
    case Spoof = 'spoof';       // なりすまし対策で断った（照合していない）
}