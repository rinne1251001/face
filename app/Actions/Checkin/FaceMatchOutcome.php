<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Models\MatchLog;
use App\Models\Student;

/** MatchFace の結果。$student は Matched のときだけ入る */
final readonly class FaceMatchOutcome
{
    public function __construct(
        public FaceMatchStatus $status,
        public ?Student $student,
        public MatchLog $log,
    ) {}
}