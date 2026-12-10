<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Enums\AttendanceMethod;
use App\Models\Attendance;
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

        foreach ($slots as $slot) {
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

        return new CheckinOutcome($student, $recorded, $existing);
    }
}