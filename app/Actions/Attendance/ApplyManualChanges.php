<?php

declare(strict_types=1);

namespace App\Actions\Attendance;

use App\Enums\AttendanceMethod;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Teacher;
use App\Services\AttendanceMonthStats;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 表から変えた出欠を、まとめて保存する（担当教師の出席一覧と、担任のクラスの表で共通）
 *
 * 画面を開いたあとで記録が変わっていたセルは、反映しない（先生が見ていない記録を、気づかずに上書きしないため）
 *   いまの記録が、画面に出ていた出欠（ManualChange::$expected）と違えば、そのセルだけ飛ばして、呼ぶ側に知らせる（ManualChangeResult）
 *   例：「未記録」の表で全員を「欠席」にしているあいだに、受付で「出席」が入った
 *   いまの記録が、変えたあとの出欠ともう同じなら、することがないので、変更なしと同じに扱う（知らせない）
 *
 * このトランザクションだけ READ COMMITTED にする（MySQL・MariaDB）
 *   REPEATABLE READ の FOR UPDATE は、行がないと一意索引の「隙間」をロックする（gap lock）。
 *   2人が同時に保存すると、隙間ロックどうしがぶつかってデッドロックになりやすく、その間カメラの打刻（INSERT）も待たされる。
 *   READ COMMITTED なら隙間ロックを取らない。そのかわり、ロックしたあとに打刻が入ることがあるので、
 *   新しく作るときは createOrFirst（一意制約違反なら、先に入った行を読み直す）にし、二重登録は一意制約で防ぐ
 */
final class ApplyManualChanges
{
    use DetectsConcurrencyErrors; // causedByConcurrencyError()（デッドロック・ロック待ちの時間切れか）

    private const ATTEMPTS = 3; // デッドロックしたら、この回数まで最初からやり直す

    public function __construct(private readonly AttendanceMonthStats $monthStats) {}

    /**
     * @param  list<ManualChange>  $changes  表の上で変更されたセル（rosterFor() で確認済み）
     */
    public function handle(array $changes, Teacher $teacher, CarbonImmutable $date): ManualChangeResult
    {
        // 担当教師と担任が同時に保存しても、同じ順番でロックを取るのでデッドロックしにくい
        usort($changes, static fn (ManualChange $a, ManualChange $b): int => $a->lockOrder() <=> $b->lockOrder());

        /** @var Connection $connection */
        $connection = DB::connection();
        for ($attempt = 1; ; $attempt++) {
            $this->useReadCommitted($connection);
            try {
                // やり直しはこのループでする（DB::transaction のやり直しでは、READ COMMITTED を付け直せないため）
                return $connection->transaction(fn (): ManualChangeResult => $this->apply($changes, $teacher, $date), 1);
            } catch (Throwable $e) {
                if ($attempt >= self::ATTEMPTS || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }
    }

    /** @param list<ManualChange> $changes */
    private function apply(array $changes, Teacher $teacher, CarbonImmutable $date): ManualChangeResult
    {
        $count = 0;
        $conflicts = [];

        // 前の月の出欠を変えるときは、取ってあるその月の集計を使わないようにする（分析の画面。出欠の行をロックする前に）
        $this->monthStats->touch(array_map(static fn (ManualChange $change): int => $change->subjectId, $changes), $date);

        foreach ($changes as $change) {
            $keys = $change->keys($date);
            // FOR UPDATE はコミット済みの最新の行を読んでロックする（行がなければ何もロックしない）
            $current = Attendance::query()->where($keys)->lockForUpdate()->first();

            // 画面でも未記録で、いまも行がなく、記録を作る：同時に打刻が入っていたら、その行を読み直す（下の確認で、反映しない）
            if ($current === null && $change->status !== null && $change->expected === null) {
                $created = Attendance::query()->createOrFirst($keys, [
                    'status' => $change->status,
                    'method' => AttendanceMethod::Manual,
                    'teacher_id' => $teacher->id,
                ]);
                if ($created->wasRecentlyCreated) {
                    $this->logChange($keys, null, $change, $teacher);
                    $count++;

                    continue;
                }
                $current = Attendance::query()->whereKey($created->id)->lockForUpdate()->first();
            }

            if ($current?->status === $change->status) {
                continue; // 変更なし（どちらも未記録も含む）
            }
            if ($current?->status !== $change->expected) {
                $conflicts[] = ['change' => $change, 'current' => $current?->status]; // 画面を開いたあとで変わっていた

                continue;
            }

            $this->logChange($keys, $current, $change, $teacher);

            if ($change->status === null) {
                $current?->delete();
            } elseif ($current !== null) {
                // match_log_id・checked_at・time_source などは残す（顔認証の記録をたどれるように）
                // 先生が確かめて付け直したので、確認が必要の印と、食い違う打刻の時刻は消す（ConfirmReviews と同じ）
                $current->update([
                    'status' => $change->status,
                    'method' => AttendanceMethod::Manual,
                    'teacher_id' => $teacher->id,
                    'needs_review' => false,
                    'conflict_at' => null,
                ]);
            }
            $count++;
        }

        return new ManualChangeResult($count, $conflicts);
    }

    /** @param array{student_id: int, subject_id: int, date: string, period: int} $keys */
    private function logChange(array $keys, ?Attendance $current, ManualChange $change, Teacher $teacher): void
    {
        AttendanceChange::query()->create($keys + [
            'action' => AttendanceChange::ACTION_CHANGE,
            'before_status' => $current?->status->value,
            'after_status' => $change->status?->value,
            'before_method' => $current?->method->value,
            // 顔認証・入校証の記録を変えた・消したときは、その受付の request_id を残す
            // （端末にたまっていた送り直しが、あとから届いても記録し直さない。RecordAttendance）
            'request_id' => $current?->request_id,
            'teacher_id' => $teacher->id,
        ]);
    }

    // 次に始めるトランザクションだけ READ COMMITTED にする（MySQL・MariaDB。ほかのデータベースはそのまま）
    //   すでにトランザクションの中（テストや、呼ぶ側のトランザクション）では変えられないので、何もしない
    private function useReadCommitted(Connection $connection): void
    {
        if ($connection->transactionLevel() === 0
            && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }
}
