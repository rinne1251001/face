<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Enums\AttendanceMethod;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\Student;
use App\Services\Checkin\CheckinOutcome;
use App\Services\Checkin\LessonSlot;
use App\Services\Checkin\OccurredAt;

// 出席か遅刻を記録する（記録済みの授業は上書きしない）
//
// あえてトランザクションで包まない：REPEATABLE READ のトランザクションの中で createOrFirst を何回も呼ぶと、
// 2件目からの「一意制約違反 → 読み直し」が古いスナップショットを読んで、例外になることがあるため。
// 途中で失敗しても、同じ request_id で送り直せば残りが記録され、返事も recorded になる。
//
// 判定に使った時刻の根拠（time_source・client_captured_at・needs_review）も一緒に残す（OccurredAt）
//
// 先生が手動で変えた・消した記録の送り直しは、記録し直さない（attendance_changes に、その受付の request_id が残っている）
//   1回目の送信はサーバーに届いて記録されたが、返事が端末に届かずに端末にたまり、そのあいだに先生が誤認識に気づいて
//   記録を消した、というときに、端末の送り直しで記録が戻らないようにする（返事は revised）
final class RecordAttendance
{
    /**
     * @param  list<LessonSlot>  $slots  受付時間の中だと確かめた授業
     * @param  AttendanceMethod  $method  記録の方法（Face / CardFace / Card。手動の Manual は ApplyManualChanges が使う）
     * @param  int|null  $matchLogId  顔認証の照合ログ（入校証のみのときは null）
     */
    public function handle(
        Student $student,
        array $slots,
        AttendanceMethod $method,
        OccurredAt $occurred,
        string $requestId,
        ?int $matchLogId = null,
    ): CheckinOutcome {
        $recorded = [];
        $existing = [];
        $revised = [];

        // この受付（request_id）の記録を、先生が手動で変えた・消した授業（「授業ID-時限」 => true）
        /** @var array<string, true> $revisedKeys */
        $revisedKeys = AttendanceChange::query()
            ->where('request_id', $requestId)
            ->where('action', AttendanceChange::ACTION_CHANGE)
            ->get(['subject_id', 'period'])
            ->mapWithKeys(static fn (AttendanceChange $change): array => ["{$change->subject_id}-{$change->period}" => true])
            ->all();

        foreach ($slots as $slot) {
            if (isset($revisedKeys["{$slot->subject->id}-{$slot->period}"])) {
                $revised[] = $slot;
                continue;
            }

            // 判定に使う時刻はこの1つだけ（受付時間の確認と、出席・遅刻の判定で食い違わない）
            $status = $slot->window->statusAt($occurred->at);
            if ($status === null) {
                continue;
            }

            $attendance = Attendance::query()->createOrFirst(
                [
                    'student_id' => $student->id,
                    'subject_id' => $slot->subject->id,
                    'date' => $occurred->at->toDateString(),
                    'period' => $slot->period,
                ],
                [
                    'status' => $status,
                    'method' => $method,
                    'match_log_id' => $matchLogId,
                    'request_id' => $requestId,
                ] + $occurred->toAttendanceAttributes(),
            );

            $row = ['slot' => $slot, 'attendance' => $attendance];
            // 同じ request_id の再送は「今回記録した」と同じ返事にする
            if ($attendance->wasRecentlyCreated || $attendance->request_id === $requestId) {
                $recorded[] = $row;
            } else {
                $existing[] = $row;
            }
        }

        return new CheckinOutcome($student, $recorded, $existing, $revised);
    }
}