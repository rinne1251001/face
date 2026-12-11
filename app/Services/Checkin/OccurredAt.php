<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Enums\TimeSource;
use Carbon\CarbonImmutable;

// 出席・遅刻の判定に使う「打刻が起きた時刻」（CheckinTime::resolve() が作る）
//   at               … 判定に使う時刻
//   source           … どの時刻を使ったか（attendances.time_source に入る）
//   receivedAt       … サーバーに届いた時刻
//   clientCapturedAt … 端末が送ってきた時刻そのもの（使わなかったときも、監査のために残す。送られてこなければ null）
//   needsReview      … 先生の確認が必要か（回線が切れていて、あとから届いた打刻など。attendances.needs_review に入る）
final readonly class OccurredAt
{
    public function __construct(
        public CarbonImmutable $at,
        public TimeSource $source,
        public CarbonImmutable $receivedAt,
        public ?CarbonImmutable $clientCapturedAt = null,
        public bool $needsReview = false,
    ) {}

    // 端末の時刻を採用したか（ふつうの送信・遅れて届いた送信のどちらも）
    public function fromClient(): bool
    {
        return $this->source !== TimeSource::Server;
    }

    /**
     * 端末にためてから送った受付か
     *   かざした・写した時刻（端末の時刻）から、サーバーに届くまでに $inlineSeconds 秒より長くかかったもの
     *   端末の時刻が送られてこなかった受付は、ためてから送ったとはみなさない
     *   （どの時刻で判定するかを決め直したあと（within()）でも、端末が送ってきた時刻そのもので比べる）
     */
    public function wasQueued(int $inlineSeconds): bool
    {
        return $this->clientCapturedAt !== null
            && $this->receivedAt->getTimestamp() - $this->clientCapturedAt->getTimestamp() > $inlineSeconds;
    }

    /**
     * 受付時間の内か外かで、使う時刻を決め直す
     *   この時刻（端末の時刻）で受付時間の外でも、サーバーに届いた時刻なら内のときは、届いた時刻を使う
     *   （closed を返すのは、端末の時刻でもサーバーに届いた時刻でも受付時間の外のときだけにする）
     *   端末の時刻をやめて届いた時刻に替えたときは、遅れて届いた送信なら確認が必要のままにする
     *   どちらでも受付時間の外なら null（closed）
     *
     * @param  callable(CarbonImmutable): bool  $isOpen  その時刻に、受付時間の授業があるか
     */
    public function within(callable $isOpen): ?self
    {
        if ($isOpen($this->at)) {
            return $this;
        }
        if ($this->source !== TimeSource::Server && $isOpen($this->receivedAt)) {
            return new self($this->receivedAt, TimeSource::Server, $this->receivedAt, $this->clientCapturedAt, $this->needsReview);
        }

        return null;
    }

    /**
     * attendances に入れる値
     *
     * @return array{checked_at: CarbonImmutable, time_source: TimeSource, client_captured_at: CarbonImmutable|null, needs_review: bool}
     */
    public function toAttendanceAttributes(): array
    {
        return [
            'checked_at' => $this->at,
            'time_source' => $this->source,
            'client_captured_at' => $this->clientCapturedAt,
            'needs_review' => $this->needsReview,
        ];
    }
}