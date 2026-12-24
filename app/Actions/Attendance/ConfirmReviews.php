<?php

declare(strict_types=1);

namespace App\Actions\Attendance;

use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 遅れて届いた打刻（needs_review）を、先生が確かめて「確認済み」にする（担当教師の出席一覧と、担任のクラスの表で共通）
 *   出欠の状態は変えない。確認の印（needs_review）と、食い違う打刻の時刻（conflict_at）だけを消し、だれが・いつ確認したかを attendance_changes に残す（action = review）
 *     （conflict_at を残すと、次に別の打刻が食い違ったとき、確認済みの古い打刻の時刻が「要確認」の理由に出る。
 *       どんな打刻が届いたかは、attendance_changes の conflict に残っている）
 *   出欠が違っていたときは、表で変えて「反映」する（ApplyManualChanges。変えたときも印は外れる）
 *
 * 行のロック：1行ずつ「印が付いている行だけ書き換える」UPDATE にする（ロックは主キーの1行だけ。範囲のロックを取らないので、
 * 同じ時間の受付（INSERT）を待たせない）。同時に2人が確認しても、書き換えられた人だけが記録を残す
 */
final class ConfirmReviews
{
    /**
     * @param  Builder<Attendance>  $scope  確認済みにしてよい記録（授業・日付・生徒で絞ったもの）
     * @param  list<int>  $shownIds  画面に「要確認」と出ていた記録の ID（この分だけ。画面を開いたあとで届いた打刻は、まだ見ていないので残す）
     * @return int 確認済みにした件数
     */
    public function handle(Builder $scope, array $shownIds, Teacher $teacher): int
    {
        $ids = (clone $scope)
            ->whereKey($shownIds)
            ->where('needs_review', true)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $count = 0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id, $teacher): int {
                $updated = Attendance::query()
                    ->whereKey($id)
                    ->where('needs_review', true)
                    ->update(['needs_review' => false, 'conflict_at' => null]); // updated_at は Eloquent が入れる
                if ($updated !== 1) {
                    return 0; // ほかの先生が先に確認した・表から変えた
                }

                /** @var Attendance $attendance 書き換えたあとの行（同じトランザクションなので、いまの状態が読める） */
                $attendance = Attendance::query()->findOrFail($id);
                AttendanceChange::query()->create([
                    'student_id' => $attendance->student_id,
                    'subject_id' => $attendance->subject_id,
                    'date' => $attendance->date,
                    'period' => $attendance->period,
                    'action' => AttendanceChange::ACTION_REVIEW,
                    'before_status' => $attendance->status->value,
                    'after_status' => $attendance->status->value,
                    'before_method' => $attendance->method->value,
                    'request_id' => $attendance->request_id,
                    'teacher_id' => $teacher->id,
                ]);

                return 1;
            });
        }

        return $count;
    }
}
