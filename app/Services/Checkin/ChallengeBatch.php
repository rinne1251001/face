<?php

declare(strict_types=1);

namespace App\Services\Checkin;

/**
 * 使い捨ての値を発行した結果（ChallengeIssuer::issue() が返す）
 *   challenges   … 発行した値（同じ batch_id の送り直しなら、前に発行したものと同じ値）
 *   unused       … このログインに出した、まだ使われていない値の数（いま発行した分も含む）
 *   limitReached … 上限（max_unused）に届いていて、1つも発行できなかったか
 */
final readonly class ChallengeBatch
{
    // 端末に返す reason の値（発行できなかった理由）
    public const REASON_LIMIT = 'too_many_unused';

    /** @param  list<array{nonce: string, action: string, expires_at: string}>  $challenges */
    public function __construct(
        public array $challenges,
        public int $unused = 0,
        public bool $limitReached = false,
    ) {}

    /**
     * 端末に返す値（reason・message は、上限に届いて発行できなかったときだけ入る）
     *
     * @return array{challenges: list<array{nonce: string, action: string, expires_at: string}>, reason: string|null, message: string|null}
     */
    public function toResponse(): array
    {
        return [
            'challenges' => $this->challenges,
            'reason' => $this->limitReached ? self::REASON_LIMIT : null,
            'message' => $this->limitReached ? '確認用の値を発行できる数の上限に届いています。ログインし直すと、また発行できます。' : null,
        ];
    }
}
