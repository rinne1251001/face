<?php

declare(strict_types=1);

namespace App\Services\Checkin;

/**
 * 使い捨ての値を確かめた結果（ChallengeIssuer::consume() が返す）
 *   以前は「問題なければ null」を返していたため、呼ぶ側が戻り値を見落とすと、確認がそのまま飛ばされた
 *   成功も1つの値にして、passed() で確かめないと先へ進めない形にする（consume() には #[\NoDiscard] も付ける）
 */
final readonly class ChallengeCheck
{
    private function __construct(
        public ?ChallengeFailure $failure,
    ) {}

    public static function ok(): self
    {
        return new self(null);
    }

    public static function failed(ChallengeFailure $failure): self
    {
        return new self($failure);
    }

    /**
     * 確認できたか（false なら $this->failure に理由が入っている）
     *
     * @phpstan-assert-if-false !null $this->failure
     *
     * @phpstan-assert-if-true null $this->failure
     */
    public function passed(): bool
    {
        return $this->failure === null;
    }
}
