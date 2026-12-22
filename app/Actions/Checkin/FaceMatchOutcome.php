<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Checkin\ChallengeFailure;

/**
 * MatchFace の結果
 *   student          … Matched のときだけ入る
 *   log              … 照合ログ（使い捨ての値が合わず、照合しなかったときは null）
 *   challengeFailure … ChallengeFailed のときの理由
 */
final readonly class FaceMatchOutcome
{
    public function __construct(
        public FaceMatchStatus $status,
        public ?Student $student,
        public ?MatchLog $log,
        public ?ChallengeFailure $challengeFailure = null,
    ) {}
}
