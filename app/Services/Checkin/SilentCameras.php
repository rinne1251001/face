<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Camera;
use App\Services\CheckinWindow;
use App\Services\ClassHours;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * 通信が止まっている教室のカメラ（管理者のどの画面でも、上に出す。admin/partials/silent-cameras）
 *   教室のパソコンは、画面を開いている間、長くても1分ごとに通信してくる（Camera::markSeen()）。
 *   それが silentAfterSeconds 秒より長く途絶えているカメラのうち、いま気づかないと受付が失われるものだけを選ぶ
 *     ・その教室の授業の受付時間（今日の最初の受付開始 〜 最後の受付終了）の間のカメラ
 *       授業のない教室・授業のない日・放課後は、パソコンを切っていてもよいので入れない
 *     ・今日の受付が、未送信のまま端末に残っているカメラ（時間帯によらない。今日のうちに送らないと、記録できなくなるため）
 *   「ログインできる」を外したカメラは、使っていないので入れない
 */
final readonly class SilentCameras
{
    public function __construct(
        private ClassroomLessonCache $lessons,
        private ClassHours $classHours,
        private ClockInterface $clock,
        private int $silentAfterSeconds, // config/school.php の checkin.camera_silent_after_seconds
    ) {}

    /** @return list<Camera> 教室名の順（classroom を読み込んである） */
    public function find(): array
    {
        $now = CarbonImmutable::instance($this->clock->now());
        $inClassHours = $this->classHours->contains($now);

        $silent = Camera::query()
            ->with('classroom')
            ->where('can_login', true)
            ->where(fn (Builder $camera): Builder => $camera
                ->whereNull('last_seen_at')
                ->orWhere('last_seen_at', '<', $now->subSeconds($this->silentAfterSeconds)))
            // 授業の時間帯の外なら、未送信が残っているカメラだけを調べる
            ->when(! $inClassHours, static fn (Builder $camera): Builder => $camera
                ->where('pending_count', '>', 0)
                ->where('last_seen_at', '>=', $now->startOfDay()))
            ->get()
            ->filter(fn (Camera $camera): bool => self::hasPendingOf($camera, $now) || ($inClassHours && $this->isExpected($camera, $now)))
            ->sortBy(static fn (Camera $camera): string => $camera->classroom->name ?? '');

        return array_values($silent->all());
    }

    // 今日の受付が、未送信のまま残っているか
    private static function hasPendingOf(Camera $camera, CarbonImmutable $now): bool
    {
        return $camera->pending_count > 0 && $camera->last_seen_at?->isSameDay($now) === true;
    }

    // いま、この教室のカメラが動いているはずか（今日の最初の受付開始 〜 最後の受付終了）
    private function isExpected(Camera $camera, CarbonImmutable $now): bool
    {
        $today = $now->startOfDay();
        $windows = array_map(
            static fn (array $lesson): CheckinWindow => CheckinWindow::for($today, $lesson['period']),
            $this->lessons->forClassroom($camera->classroom_id, $today), // 時限の順
        );
        if ($windows === []) {
            return false; // 今日、この教室の授業はない
        }

        return $windows[0]->hasOpened($now) && ! $windows[count($windows) - 1]->hasClosed($now);
    }
}
