<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Enums\TimeSource;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

// 打刻が起きた時刻を決める（config/school.php の checkin。値は AppServiceProvider が渡す）
//   かざしてから届くまでの時間（age）は、端末の captured_at と sent_at（送った時刻。同じ時計）の差で数える
//     同じ時計どうしの差なので、端末の時計がずれていても正しく出る。sent_at が送られてこなければ、届いた時刻との差（lag）で数える
//     age が max_client_lag_seconds まで … その場の送信。lag が -max_client_lead_seconds 〜 max_client_lag_seconds なら端末の時刻（Client）、
//                                           それ以外（端末の時計がずれている）なら、サーバーに届いた時刻（Server）
//     age が max_delayed_seconds までで、同じ日 … 端末にためておいた送信。端末の時刻（ClientDelayed・先生の確認が必要）
//                                                 端末の時計がずれているときは、届いた時刻から age だけ戻した時刻
//     それより古い・日付が違う … 期限切れ（OccurredAt::expired()）。記録しない
//       届いた時刻の打刻とみなすと、朝かざした生徒が、午後に届いた時刻の時限に「いた」ことになってしまうため
//   captured_at が送られてこなかったときは、届いた時刻（Server）
//   端末の時刻を使わなかったときも、送られてきた値は clientCapturedAt に残す（監査のため）
//   端末の時刻（Client）で判定して、届いた時刻なら出席・遅刻が変わる境目の打刻は、記録するときに確認が必要の印を付ける
//   （OccurredAt::needsReviewFor()。端末の時刻は端末の申告なので、境目の操作を先生が見られるように）
//
// サーバーに届いた時刻は now() で取る（時計は PSR-20 の ClockInterface。テストでは時刻を固定した時計を渡せる）
final readonly class CheckinTime
{
    public const CLIENT_FORMAT = 'Y-m-d\TH:i:s.v\Z';    // 端末が送る captured_at の形（JS の Date#toISOString()。例：2026-12-07T00:00:00.123Z）

    private int $maxDelayedSeconds; // 端末にためておいた送信を、何秒前の分まで受け付けるか（max_client_lag_seconds より短くはしない）

    /**
     * @param  int  $maxLagSeconds  端末で起きてから届くまでの許容遅延（再送を含む）
     * @param  int  $maxLeadSeconds  端末の時計が進んでいる許容幅
     * @param  int  $maxDelayedSeconds  端末にためておいた送信を、何秒前の分まで受け付けるか
     */
    public function __construct(
        private int $maxLagSeconds,
        private int $maxLeadSeconds,
        int $maxDelayedSeconds,
        private ClockInterface $clock,
    ) {
        $this->maxDelayedSeconds = max($maxLagSeconds, $maxDelayedSeconds);
    }

    // サーバーに届いた時刻（1回の受付の中では、最初に1回だけ取って使い回す）
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }

    // 端末にためておいた送信を、何秒前の分まで受け付けるか（同じ request_id の再送を受け付ける期間にも使う。MatchFace）
    public function maxDelayedSeconds(): int
    {
        return $this->maxDelayedSeconds;
    }

    /**
     * @param  string|null  $capturedAt  かざした・写した時刻（CLIENT_FORMAT。端末の時計）
     * @param  string|null  $sentAt  送った時刻（CLIENT_FORMAT。captured_at と同じ時計。送られてこなければ null）
     */
    public function resolve(?string $capturedAt, CarbonImmutable $receivedAt, ?string $sentAt = null): OccurredAt
    {
        if ($capturedAt === null) {
            return new OccurredAt($receivedAt, TimeSource::Server, $receivedAt);
        }

        $client = CarbonImmutable::parse($capturedAt)->setTimezone($receivedAt->getTimezone());
        $lag = $receivedAt->getTimestamp() - $client->getTimestamp(); // 正の値：端末の時刻のほうが前
        $age = $sentAt === null ? $lag : max(0, CarbonImmutable::parse($sentAt)->getTimestamp() - $client->getTimestamp());

        // その場の送信（送り直しを含む）
        if ($age <= $this->maxLagSeconds) {
            // 端末の時計がずれている（先に進みすぎ・遅れすぎ）：起きたばかりの打刻なので、届いた時刻を使う
            if ($lag < -$this->maxLeadSeconds || $lag > $this->maxLagSeconds) {
                return new OccurredAt($receivedAt, TimeSource::Server, $receivedAt, $client);
            }

            // 端末の時計が少し進んでいても、届いた時刻より後にはしない
            //   届いた時刻で判定すると出席・遅刻が変わるときは、記録するときに確認が必要の印を付ける（OccurredAt::needsReviewFor()）
            return new OccurredAt($client->lessThan($receivedAt) ? $client : $receivedAt, TimeSource::Client, $receivedAt, $client);
        }

        // 端末にためておいて、あとから届いた送信。端末の時計が合っていれば端末の時刻、ずれていれば届いた時刻から age だけ戻した時刻
        $at = abs($lag - $age) <= $this->maxLagSeconds ? $client : $receivedAt->subSeconds($age);
        if ($age <= $this->maxDelayedSeconds && $at->isSameDay($receivedAt)) {
            return new OccurredAt($at, TimeSource::ClientDelayed, $receivedAt, $client, needsReview: true);
        }

        // 古すぎる・別の日：いまの打刻として扱わない（どの時限にも記録しない）
        return OccurredAt::expired($at, $receivedAt, $client);
    }
}
