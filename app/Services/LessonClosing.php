<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RemoteLink;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * コマ（授業・日付・時限）の受付が終わったか ＝ 記録がない受講生を「欠席」として扱ってよいか
 *   分析（AttendanceStats）・担当授業の出席一覧（Teacher\AttendanceController）・担任のクラスの表（Teacher\ClassController）で共通
 *
 *   受付時間は2つある
 *     ・教室のカメラ・先生の受付 … 時限で決まる（CheckinWindow::for()）
 *     ・出席URL（RemoteLink）     … 先生がコマごとに決める（RemoteLink::window()）
 *   そのコマに出席URLがあれば、両方が終わったときに「終わった」とする
 *   （出席URLの受付が授業の終わりより後まで開いていれば、それまでは欠席にしない。在宅の生徒が、まだ記録できるため）
 *
 *   出席URLは、期間の分をまとめて1回で読む（preload()）。読んでいない日は、その授業・その日の分を1回で読む
 *   1つのリクエストの中だけで使う（読んだ出席URLを覚えておくので、シングルトンにしない）
 */
final class LessonClosing
{
    /** @var array<string, string> 「授業ID|日付|時限」 => 出席URLの受付の終わり（'H:i'） */
    private array $remoteCloses = [];

    /** @var array<int, list<array{0: string, 1: string}>> 授業ID => 読み込んだ期間（'Y-m-d' の [初日, 最終日]） */
    private array $loaded = [];

    /**
     * 授業の、期間の分の出席URLをまとめて読んでおく（コマごとに SQL を出さないため）
     *
     * @param  array<int, int>  $subjectIds
     */
    public function preload(array $subjectIds, CarbonInterface $from, CarbonInterface $to): void
    {
        $subjectIds = array_values(array_filter(
            array_unique($subjectIds),
            fn (int $id): bool => ! $this->isLoaded($id, $from->toDateString()) || ! $this->isLoaded($id, $to->toDateString()),
        ));
        if ($subjectIds === []) {
            return;
        }

        RemoteLink::query()
            ->whereIn('subject_id', $subjectIds)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['subject_id', 'date', 'period', 'closes_at'])
            ->each(function (RemoteLink $link): void {
                $this->remoteCloses[self::key($link->subject_id, $link->date, $link->period)] = $link->closes_at;
            });

        foreach ($subjectIds as $id) {
            $this->loaded[$id][] = [$from->toDateString(), $to->toDateString()];
        }
    }

    // そのコマの受付が終わったか（どちらの受付時間も終わった）
    public function hasClosed(int $subjectId, CarbonInterface $date, int $period, CarbonInterface $now): bool
    {
        if (! CheckinWindow::for($date, $period)->hasClosed($now)) {
            return false;
        }

        $day = $date->toDateString();
        if (! $this->isLoaded($subjectId, $day)) {
            $this->preload([$subjectId], $date, $date);
        }
        $closesAt = $this->remoteCloses[self::key($subjectId, $day, $period)] ?? null;
        if ($closesAt === null) {
            return true;
        }

        // 分で比べる（CheckinWindow と同じ。受付の終わりの分までは、まだ受け付けている）
        $remoteEnd = CarbonImmutable::parse("{$day} {$closesAt}", $date->getTimezone());

        return CarbonImmutable::instance($now)->startOfMinute()->gt($remoteEnd);
    }

    private function isLoaded(int $subjectId, string $day): bool
    {
        foreach ($this->loaded[$subjectId] ?? [] as [$from, $to]) {
            if ($day >= $from && $day <= $to) {
                return true;
            }
        }

        return false;
    }

    private static function key(int $subjectId, string $day, int $period): string
    {
        return "{$subjectId}|{$day}|{$period}";
    }
}
