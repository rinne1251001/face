<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Services\Checkin\CheckinResult;

enum FaceMatchStatus: string
{
    case Matched = 'matched';   // 本人と確かめられた（記録へ進む）
    case Mismatch = 'mismatch'; // 入校証の持ち主と一致しなかった
    case Unknown = 'unknown';   // 入校証なしで、候補（いまの授業の受講者とそのそっくりさん）のだれとも一致しなかった
    case Spoof = 'spoof';       // なりすまし対策で断った（照合していない）
    case Replay = 'replay';     // 前に送られた特徴量の使い回しとして断った
    case ChallengeFailed = 'challenge_failed'; // サーバーが発行した使い捨ての値・動作が合わなかった（照合していない）

    // 画面に返す result（Matched は記録の結果で決まるので、ここでは使わない）
    public function toCheckinResult(): CheckinResult
    {
        return match ($this) {
            self::Mismatch => CheckinResult::Mismatch,
            self::Unknown => CheckinResult::Unknown,
            self::Spoof => CheckinResult::Spoof,
            self::Replay => CheckinResult::Replay,
            self::ChallengeFailed => CheckinResult::ChallengeFailed,
            self::Matched => throw new \LogicException('一致したときの result は、記録の結果（CheckinOutcome）で決まる'),
        };
    }
}
