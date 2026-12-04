<?php

declare(strict_types=1);

namespace App\Actions\Attendance;

use App\Enums\AttendanceMethod;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ApplyManualChanges
{
    private const ATTEMPTS = 3; // デッドロック時は Laravel が自動で再試行する

    /**
     * @param list<ManualChange> $changes 表の上で変更されたセル（rosterFor() で確認済み）
     * @return int 変更した件数
     */
    public function handle(array $changes, Teacher $teacher, CarbonImmutable $date): int
    {
        // 担当教師と担任が同時に保存しても、同じ順番でロックを取るのでデッドロックしにくい
        usort($changes, static fn (ManualChange $a, ManualChange $b): int => $a->lockOrder() <=> $b->lockOrder());

        return DB::transaction(function () use ($changes, $teacher, $date): int {
            $count = 0;

            foreach ($changes as $change) {
                $keys = $change->keys($date);
                // FOR UPDATE は最新のコミット済みの行を読む（スナップショットを読まない）。
                // 行が無ければ一意索引の隙間をロックするので、カメラの打刻はこのコミットまで待つ
                $current = Attendance::query()->where($keys)->lockForUpdate()->first();

                if ($current?->status === $change->status) {
                    continue; // 変更なし（どちらも未記録も含む）
                }

                AttendanceChange::query()->create($keys + [
                    'before_status' => $current?->status->value,
                    'after_status' => $change->status?->value,
                    'before_method' => $current?->method->value,
                    'teacher_id' => $teacher->id,
                ]);

                if ($change->status === null) {
                    $current?->delete();
                } elseif ($current === null) {
                    Attendance::query()->create($keys + [
                        'status' => $change->status,
                        'method' => AttendanceMethod::Manual,
                        'teacher_id' => $teacher->id,
                    ]);
                } else {
                    // match_log_id と checked_at は残す（顔認証の記録をたどれるように）
                    $current->update([
                        'status' => $change->status,
                        'method' => AttendanceMethod::Manual,
                        'teacher_id' => $teacher->id,
                    ]);
                }
                $count++;
            }

            return $count;
        }, self::ATTEMPTS);
    }
}