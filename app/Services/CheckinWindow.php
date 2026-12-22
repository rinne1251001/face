<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Container\Container;

// ある日・ある時限の、顔認証の受付時間と、出席・遅刻の判定（時刻は config/school.php。SchoolPeriods）
//   授業開始の30分前 〜 開始時刻   … 出席（例：1限なら 8:30 〜 9:00）
//   開始時刻を過ぎてから 〜 終了時刻 … 遅刻（例：9:01 〜 9:50）
//   それより前・後                 … 受け付けない
// 時刻は「分」で比べる（9:00:40 は 9:00 として出席にする。時計の表示と合わせるため）
// 顔認証をしなかった生徒は、受付が終わった（hasClosed）時点で欠席として扱う
// 公欠と、受付時間の外の出欠は、教師が出席一覧から手動で登録する
//
// 時刻は CarbonImmutable で持つ（readonly でも、Carbon（変更できる日時）だと ->addMinute() で中身が書き換わり、
// 同じ受付時間を使うほかの判定まで変わってしまうため）
//
// 使い方：$window = CheckinWindow::for(today(), 1); $window->statusAt(now()); // AttendanceStatus::Present / Late / null
//   時限の時刻（SchoolPeriods）を渡さなければ、コンテナから取る（テストでは渡すか、コンテナに結びつけ直す）
final class CheckinWindow
{
    private function __construct(
        public readonly CarbonImmutable $opensAt,  // 受付開始（この分から出席）
        public readonly CarbonImmutable $startsAt, // 授業開始（この分までは出席、次の分から遅刻）
        public readonly CarbonImmutable $closesAt, // 授業終了（この分まで遅刻として受け付ける）
    ) {}

    public static function for(CarbonInterface $date, int $period, ?SchoolPeriods $periods = null): self
    {
        $periods ??= Container::getInstance()->make(SchoolPeriods::class);
        $times = $periods->times($period);
        $day = $date->toDateString();

        $startsAt = CarbonImmutable::parse("{$day} {$times['start']}");

        return new self(
            $startsAt->subMinutes($periods->opensBeforeMinutes),
            $startsAt,
            CarbonImmutable::parse("{$day} {$times['end']}"),
        );
    }

    // 出席URLの受付時間（RemoteLink::window()）：$opensAt 〜 $closesAt の分は、いつでも出席（遅刻にしない）
    //   教室のカメラの受付時間（for()）とは別に、先生が決める。授業開始（startsAt）を受付の終わりにそろえるので、遅刻の時間はない
    public static function between(CarbonImmutable $opensAt, CarbonImmutable $closesAt): self
    {
        return new self($opensAt, $closesAt, $closesAt);
    }

    // その時刻に顔認証したときの状態：出席（Present）か遅刻（Late）。受付時間の外なら null
    public function statusAt(CarbonInterface $time): ?AttendanceStatus
    {
        $minute = $this->minute($time);

        return match (true) {
            $minute->lt($this->opensAt) => null,      // 受付前
            $minute->lte($this->startsAt) => AttendanceStatus::Present,
            $minute->lte($this->closesAt) => AttendanceStatus::Late,
            default => null,                          // 受付終了後
        };
    }

    // その時刻に受付時間の中か
    public function isOpenAt(CarbonInterface $time): bool
    {
        return $this->statusAt($time) !== null;
    }

    // 受付が始まったか
    public function hasOpened(CarbonInterface $time): bool
    {
        return $this->minute($time)->gte($this->opensAt);
    }

    // 受付が終わったか（終わったあとは、顔認証をしなかった生徒を欠席として扱う）
    public function hasClosed(CarbonInterface $time): bool
    {
        return $this->minute($time)->gt($this->closesAt);
    }

    // 画面表示用：「8:30〜9:00 は出席、9:01〜9:50 は遅刻」
    public function label(): string
    {
        return $this->presentLabel().' は出席、'.$this->lateLabel().' は遅刻';
    }

    // 画面表示用：出席になる時間「8:30〜9:00」（受付開始 〜 授業開始）
    public function presentLabel(): string
    {
        return $this->opensAt->format('G:i').'〜'.$this->startsAt->format('G:i');
    }

    // 画面表示用：遅刻になる時間「9:01〜9:50」（授業開始の次の分 〜 授業終了。時刻は分で比べるので、開始の分までは出席）
    public function lateLabel(): string
    {
        return $this->startsAt->addMinute()->format('G:i').'〜'.$this->closesAt->format('G:i');
    }

    // 秒を切り捨てた時刻（元の時刻は変えない）
    private function minute(CarbonInterface $time): CarbonImmutable
    {
        return CarbonImmutable::instance($time)->startOfMinute();
    }
}
