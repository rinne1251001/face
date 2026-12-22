<?php

declare(strict_types=1);

namespace App\Services\Face;

final readonly class MatchResult
{
    /**
     * @param  list<array{student_id: int, similarity: float}>  $candidates  近かった順の候補（identify()・identifyAmong() のとき。照合テストの画面に出す。照合ログには入れない）
     */
    public function __construct(
        public bool $accepted,
        public ?int $bestStudentId,
        public ?int $secondStudentId,
        public ?float $similarity,
        public ?float $margin,
        public array $candidates = [],
    ) {}

    /** @return array{student_id: int|null, second_student_id: int|null, similarity: float|null, margin: float|null, accepted: bool} */
    public function toLogAttributes(): array
    {
        return [
            'student_id' => $this->bestStudentId,
            'second_student_id' => $this->secondStudentId,
            'similarity' => $this->similarity,
            'margin' => $this->margin,
            'accepted' => $this->accepted,
        ];
    }
}
