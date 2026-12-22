<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use DateTimeImmutable;
use Illuminate\Http\Request;

/**
 * 受付の送信が「端末にためておいた受付の送り直し」か（回数制限の枠を分けるため。AppServiceProvider の RateLimiter::for()）
 *   かざした・写した時刻（captured_at）から、サーバーに届くまでにどれだけたったかで決める（ヘッダーなどの申告だけでは決めない）
 *     決め方は OccurredAt::wasQueued()（教室のカメラの一時停止の判定と同じ）
 *     ・判定に端末の時刻を使う送信だけ（CheckinTime::resolve() で決める）
 *       → 遅れて届いたことにすると、出席・遅刻はその時刻で判定され、max_client_lag_seconds を超えると要確認の印が付く
 *         先の時刻のものは届いた時刻で判定し、古すぎる（max_delayed_seconds を超えた）・日付が違うものは記録しないので、送り直しとはみなさない
 *     ・queued_after_seconds 秒より遅れて届いたもの
 *   captured_at・sent_at も端末の申告なので、完全には防げない。そのため、回数制限は送り直しの枠とは別に、合計の枠でも数える
 *   回数制限は入力のチェック（FormRequest）より前に動くので、captured_at の形はここで確かめる（形が違えば、送り直しとはみなさない）
 */
final readonly class QueuedCheckin
{
    public function __construct(
        private CheckinTime $time,
        private int $queuedAfterSeconds, // config/school.php の checkin.queued_after_seconds
    ) {}

    public function claimedBy(Request $request): bool
    {
        $capturedAt = $request->input('captured_at');
        if (! is_string($capturedAt) || ! self::hasClientFormat($capturedAt)) {
            return false;
        }
        $sentAt = $request->input('sent_at');
        if (! is_string($sentAt) || ! self::hasClientFormat($sentAt)) {
            $sentAt = null;
        }

        // 判定に端末の時刻を使う受付で、queued_after_seconds 秒より遅れて届いたもの（教室のカメラの一時停止の判定と同じ）
        return $this->time->resolve($capturedAt, $this->time->now(), $sentAt)->wasQueued($this->queuedAfterSeconds);
    }

    // 端末が送る形（CheckinTime::CLIENT_FORMAT）か。入力のチェックの date_format と同じ確かめ方
    private static function hasClientFormat(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!'.CheckinTime::CLIENT_FORMAT, $value);

        return $date !== false && $date->format(CheckinTime::CLIENT_FORMAT) === $value;
    }
}
