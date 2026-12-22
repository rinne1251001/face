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
//   端末の時刻で判定した境目の打刻にも、確認が必要の印を付ける（OccurredAt::needsReviewFor()）
// どの端末で記録したか（教室のカメラ camera_id ／ 先生の受付の画面 recorded_by_teacher_id ／ 出席URL remote_link_id）も残す（監査のため）
//
// 先生が手動で変えた・消した記録の送り直しは、記録し直さない（attendance_changes に、その受付の request_id が残っている）
//   1回目の送信はサーバーに届いて記録されたが、返事が端末に届かずに端末にたまり、そのあいだに先生が誤認識に気づいて
//   記録を消した、というときに、端末の送り直しで記録が戻らないようにする（返事は revised）
//   「先生が変えたか」を読んでから記録を作るまでの間に、先生の変更が確定することもあるので、
//   記録を新しく作ったときは、作ったあとでもう一度確かめ、変えられていたら作った記録を取り消す
//   取り消すのは「この受付が作ったまま」の行だけ。作った直後に先生が表から変えた行（ApplyManualChanges は
//   method を manual に、teacher_id を先生にする。request_id はそのまま残る）は、先生が決めた出欠なので消さない
//   先生の変更は、その受付の生徒の分だけを見る（request_id は端末が作る値なので、ほかの生徒の変更と混ぜない）
final class RecordAttendance
{
    /**
     * @param  list<LessonSlot>  $slots  受付時間の中だと確かめた授業
     * @param  AttendanceMethod  $method  記録の方法（Face / CardFace / Card / Url。手動の Manual は ApplyManualChanges が使う）
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $source  記録した端末（教室のカメラ、先生の受付の画面、または出席URL）
     * @param  int|null  $matchLogId  顔認証の照合ログ（入校証のみのときは null）
     */
    public function handle(
        Student $student,
        array $slots,
        AttendanceMethod $method,
        OccurredAt $occurred,
        string $requestId,
        array $source,
        ?int $matchLogId = null,
    ): CheckinOutcome {
        $date = $occurred->at->toDateString();
        $device = self::deviceAttributes($source);

        // この受付（request_id）の、この生徒の記録を、先生が手動で変えた・消した授業
        $revisedKeys = $this->revisedKeys($requestId, $student->id, $date);

        /** @var list<array{key: string, kind: 'recorded'|'created'|'existing'|'revised', slot: LessonSlot, attendance: Attendance|null}> $rows 授業の順 */
        $rows = [];
        foreach ($slots as $slot) {
            $key = self::key($slot->subject->id, $slot->period);
            if (isset($revisedKeys[$key])) {
                $rows[] = ['key' => $key, 'kind' => 'revised', 'slot' => $slot, 'attendance' => null];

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
                    'date' => $date,
                    'period' => $slot->period,
                ],
                [
                    'status' => $status,
                    'method' => $method,
                    'match_log_id' => $matchLogId,
                    'request_id' => $requestId,
                ] + $device + $occurred->toAttendanceAttributes($slot->window),
            );

            // 同じ request_id の再送は「今回記録した」と同じ返事にする
            $kind = match (true) {
                $attendance->wasRecentlyCreated => 'created',
                $attendance->request_id === $requestId => 'recorded',
                default => 'existing',
            };
            $rows[] = ['key' => $key, 'kind' => $kind, 'slot' => $slot, 'attendance' => $attendance];
        }

        // 新しく作った記録があれば、先生の変更をもう一度確かめる（読んでから作るまでの間に、先生が変えた・消していたら取り消す）
        //   取り消すのは、この受付が作ったままの行だけ
        //     ・request_id が同じ（そのあと先生が消して、手動で作り直した行は request_id が null なので消さない）
        //     ・記録の方法がこの受付のまま、teacher_id が null（作った直後に先生が表から変えた行は消さない）
        //   どちらの場合も、返事は revised（先生が変更済み）。先生が変えた行はそのまま残る
        if (in_array('created', array_column($rows, 'kind'), true)) {
            $revisedKeys = $this->revisedKeys($requestId, $student->id, $date);
            foreach ($rows as $i => $row) {
                if ($row['kind'] !== 'created' || $row['attendance'] === null || ! isset($revisedKeys[$row['key']])) {
                    continue;
                }
                Attendance::query()
                    ->whereKey($row['attendance']->id)
                    ->where('request_id', $requestId)
                    ->where('method', $method)
                    ->whereNull('teacher_id')
                    ->delete();
                $rows[$i] = ['kind' => 'revised', 'attendance' => null] + $row;
            }
        }

        $recorded = [];
        $existing = [];
        $revised = [];
        foreach ($rows as $row) {
            if ($row['kind'] === 'revised' || $row['attendance'] === null) {
                $revised[] = $row['slot'];
            } elseif ($row['kind'] === 'existing') {
                $existing[] = ['slot' => $row['slot'], 'attendance' => $row['attendance']];
            } else {
                $recorded[] = ['slot' => $row['slot'], 'attendance' => $row['attendance']];
            }
        }

        return new CheckinOutcome($student, $recorded, $existing, $revised);
    }

    /**
     * この受付（request_id）の、この生徒の記録を、先生が手動で変えた・消した授業（「授業ID-時限」 => true）
     *   索引は attendance_changes の request_id（生徒・日付は、見つかった行の中で絞る）
     *
     * @return array<string, true>
     */
    private function revisedKeys(string $requestId, int $studentId, string $date): array
    {
        /** @var array<string, true> */
        return AttendanceChange::query()
            ->where('request_id', $requestId)
            ->where('student_id', $studentId)
            ->where('date', $date)
            ->where('action', AttendanceChange::ACTION_CHANGE)
            ->get(['subject_id', 'period'])
            ->mapWithKeys(static fn (AttendanceChange $change): array => [self::key((int) $change->subject_id, (int) $change->period) => true])
            ->all();
    }

    /**
     * どの端末で記録したか（attendances に入れる値）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $source
     * @return array{camera_id: int|null, recorded_by_teacher_id: int|null, remote_link_id: int|null}
     */
    private static function deviceAttributes(array $source): array
    {
        return [
            'camera_id' => $source['camera_id'] ?? null,
            'recorded_by_teacher_id' => $source['teacher_id'] ?? null,
            'remote_link_id' => $source['remote_link_id'] ?? null,
        ];
    }

    private static function key(int $subjectId, int $period): string
    {
        return "{$subjectId}-{$period}";
    }
}
