<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Enums\TimeSource;
use App\Models\CardRead;
use App\Models\MatchLog;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

// 打刻が起きた時刻を決める（config/school.php の checkin。値は AppServiceProvider が渡す）
//   かざしてから届くまでの時間（age）は、端末の captured_at と sent_at（送った時刻。同じ時計）の差で数える
//     同じ時計どうしの差なので、端末の時計がずれていても正しく出る。sent_at が送られてこなければ、届いた時刻との差（lag）で数える
//     age が max_client_lag_seconds まで … その場の送信。lag が -max_client_lead_seconds 〜 max_client_lag_seconds なら端末の時刻（Client）、
//                                           それ以外（端末の時計がずれている）なら、サーバーに届いた時刻から age だけ戻した時刻（Server）
//                                           （届くまでに時間がかかった分を、遅刻にしないように。age が 0 なら、届いた時刻そのもの）
//     age が max_delayed_seconds までで、同じ日 … 端末にためておいた送信。端末の時刻（ClientDelayed・先生の確認が必要）
//                                                 端末の時計がずれているときは、届いた時刻から age だけ戻した時刻
//     それより古い・日付が違う … 期限切れ（OccurredAt::expired()）。記録しない
//       届いた時刻の打刻とみなすと、朝かざした生徒が、午後に届いた時刻の時限に「いた」ことになってしまうため
//   captured_at が送られてこなかったときは、届いた時刻（Server）
//   端末の時刻を使わなかったときも、送られてきた値は clientCapturedAt に残す（監査のため）
//   その場の送信（Client・Server）で、届いた時刻なら出席・遅刻が変わる境目の打刻は、記録するときに確認が必要の印を付ける
//   （OccurredAt::needsReviewFor()。端末の時刻は端末の申告なので、境目の操作を先生が見られるように）
//
// 送り直し（同じ request_id の最初の送信が届いていた）は、最初の送信で決めた時刻をそのまま使う（resent()）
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
            // 端末の時計がずれている（先に進みすぎ・遅れすぎ）：端末の時刻は使えないので、届いた時刻から、かかった時間（age）だけ戻す
            //   sent_at が送られてこなければ、かかった時間がわからないので、届いた時刻のまま（age は負の数になる）
            if ($lag < -$this->maxLeadSeconds || $lag > $this->maxLagSeconds) {
                return new OccurredAt($receivedAt->subSeconds(max(0, $age)), TimeSource::Server, $receivedAt, $client);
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

    /**
     * 送り直しの判定に使う時刻：最初の送信（タッチの記録・照合ログ）で決めた時刻
     *   返事だけが回線で失われて、しばらくしてから送り直されると、同じ打刻でも、最初の送信と違う時刻になることがある
     *   例：8:29:55 にかざし、8:30:02 に届いて「出席」で記録した（届いた時刻で受け付けた。OccurredAt::within()）。
     *       3分後の送り直しは、端末にためておいた送信（ClientDelayed）になり、8:29:55 で判定するので、受付時間の外になる
     *   最初の送信でなければ（null）・時刻が残っていなければ・別の日や max_delayed_seconds より前のものなら、$occurred のまま
     *     （古い request_id で、過ぎた日の出席を記録し直させない）
     */
    public function resent(OccurredAt $occurred, CardRead|MatchLog|null $first): OccurredAt
    {
        $at = $first?->captured_at;
        $source = $first?->time_source;
        $receivedAt = $first?->created_at;
        if ($at === null || $source === null || $receivedAt === null) {
            return $occurred;
        }

        $firstReceivedAt = CarbonImmutable::instance($receivedAt);
        $fresh = $at->isSameDay($occurred->receivedAt)
            && $firstReceivedAt->gte($occurred->receivedAt->subSeconds($this->maxDelayedSeconds));

        return $fresh ? $occurred->asFirstReceived($at, $source, $firstReceivedAt) : $occurred;
    }
}
