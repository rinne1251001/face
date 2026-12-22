<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeInterface;

/**
 * 授業の時間帯（1限の受付開始から until まで）。受付が混み合う時間帯に、重い処理を動かさないために使う
 *   ・保持期間を過ぎた記録の削除（App\Services\Retention\RecordPruning）
 *   ・照合の索引・顔が似ている生徒どうしの紐づけの作り直し（App\Services\Face\FaceLookalikes・FaceIndexVersion）
 *   始まり … 1限の受付開始（periods の1限の start − checkin.opens_before）
 *   終わり … until（config/school.php の retention.prune.run_after）と、最後の時限の終わりの次の分の、遅いほう
 *            （時限の時刻を変えて、最後の時限の終わりが until より遅くなっても、授業中に動かさないように）
 *   曜日・祝日にかかわらず、毎日この時間帯とする（休みの日かどうかを調べると、リクエストのたびに SQL が出るため）
 *   時限が1つも設定されていなければ、授業の時間帯はない
 */
final readonly class ClassHours
{
    private int $from;  // 始まり（0時からの分）

    private int $until; // 終わり（0時からの分。この分からは授業の時間帯の外）

    public function __construct(SchoolPeriods $periods, string $until)
    {
        $starts = array_map(self::minutes(...), array_column($periods->periods, 'start'));
        $ends = array_map(self::minutes(...), array_column($periods->periods, 'end'));
        $untilMinutes = self::minutes($until);

        $this->from = $starts === [] ? $untilMinutes : max(0, min($starts) - $periods->opensBeforeMinutes);
        $this->until = $ends === [] ? $untilMinutes : max($untilMinutes, max($ends) + 1); // 終わりの分（16:30）までは遅刻を受け付ける
    }

    public static function fromConfig(SchoolPeriods $periods): self
    {
        return new self($periods, config()->string('school.retention.prune.run_after', '16:40'));
    }

    // $at が授業の時間帯か（アプリのタイムゾーンの時刻で渡す。時計 ClockInterface の now() など）
    public function contains(DateTimeInterface $at): bool
    {
        $minute = (int) $at->format('G') * 60 + (int) $at->format('i');

        return $minute >= $this->from && $minute < $this->until;
    }

    // '09:00' → 0時からの分（540）。'9:00' のように、時が1桁でもよい
    private static function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time, 2) + [1 => '0']);

        return $hour * 60 + $minute;
    }
}
