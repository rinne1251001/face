<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Actions\Checkin\FaceMatchOutcome;
use App\Actions\Checkin\FaceMatchStatus;
use App\Enums\AttendanceMethod;
use App\Enums\TimeSource;
use App\Models\Attendance;
use App\Models\Student;

// 受付の結果を、画面に返す返事（CheckinReply）にする。JSON にするのは App\Http\Resources\CheckinResource
//   status_label … 「出席」「遅刻」。授業が2つ以上のときは「1限 遅刻・2限 出席」
//   lesson_label … 受付結果の表の「授業」の欄（例：ITパスポート対策（1限））
//   needs_review … 回線が切れていて、あとから届いた打刻（先生の確認が必要）
//   今回記録した授業と、先に記録済みだった授業が混ざったときは、status_label・lesson_label は今回記録した分だけにし、
//   message に両方を並べる（画面の案内は「◯◯を記録しました」なので、記録済みの分を混ぜない）
final class CheckinResponse
{
    public static function from(CheckinOutcome $outcome): CheckinReply
    {
        $student = $outcome->student;
        $result = $outcome->result();

        // どの授業も受付時間の外だった（受付時間の境目をまたいだとき）。「記録済み」とは言わない
        if ($result === CheckinResult::Closed) {
            return CheckinReply::of($result, '受付時間外です。出席は記録していません。', $student);
        }

        // 端末にたまっていた送り直しで、この受付の記録は先生が手動で変えた・消していた（先生の変更を戻さない）
        if ($result === CheckinResult::Revised) {
            $lessons = implode('・', array_map(
                static fn (LessonSlot $slot): string => "{$slot->subject->name}（{$slot->period}限）",
                $outcome->revised,
            ));

            return CheckinReply::of(
                $result,
                "{$student->name} さんの{$lessons}は、先生が記録を変更していたため、この受付は反映しませんでした。",
                $student,
            )->with(['lesson_label' => $lessons]);
        }

        $several = count($outcome->recorded) + count($outcome->existing) > 1;
        $rows = $result === CheckinResult::Recorded ? $outcome->recorded : $outcome->existing;
        $statusLabel = self::statusLabel($rows, $several);
        $lessonLabel = self::lessonLabel($rows);

        $message = $result === CheckinResult::Recorded
            ? "{$student->name} さんの{$lessonLabel}を「{$statusLabel}」で記録しました。"
            : "{$student->name} さんは{$lessonLabel}の記録済みです（{$statusLabel}）。";

        // 今回記録した授業のほかに、先に記録済みの授業もあった（受付時間が重なる時間帯に、片方だけ記録済みだったとき）
        if ($result === CheckinResult::Recorded && $outcome->existing !== []) {
            $message .= self::lessonLabel($outcome->existing).'は記録済みです（'.self::statusLabel($outcome->existing, $several).'）。';
        }

        // 出席URLの「要確認」（同じ端末から何人も記録した。RemoteCheckinController::flagSharedDevice()）は、生徒には知らせない
        //   （遅れて届いた打刻ではないうえ、どうやって見つけているかを教えることになるため）
        // 入校証だけの記録は、遅れて届いたのでなくても「要確認」になる（RecordAttendance）。毎回のことなので、画面には出さない
        $needsReview = $result === CheckinResult::Recorded
            && array_filter($rows, static fn (array $row): bool => $row['attendance']->needs_review
                && $row['attendance']->method !== AttendanceMethod::Url
                && ($row['attendance']->method !== AttendanceMethod::Card || $row['attendance']->time_source === TimeSource::ClientDelayed)) !== [];
        if ($needsReview) {
            $message .= '（通信が遅れて届いたため、先生の確認が必要です）';
        }

        // 先生が手動で付けた出欠と食い違う打刻が、遅れて届いた（出欠は変えていない。RecordAttendance::flagConflict()）
        if ($result === CheckinResult::Already
            && array_filter($rows, static fn (array $row): bool => $row['attendance']->needs_review
                && $row['attendance']->method === AttendanceMethod::Manual) !== []) {
            $needsReview = true;
            $message .= '（遅れて届いた打刻と食い違うため、先生の確認が必要です）';
        }

        return CheckinReply::of($result, $message, $student)->with([
            'status_label' => $statusLabel,
            'lesson_label' => $lessonLabel,
            'needs_review' => $needsReview,
        ]);
    }

    /**
     * 顔認証で記録まで進まなかったときの返事（MatchFace の結果が Matched 以外）
     *   spoof・mismatch・replay のときは入校証の持ち主を返す（画面が名前を出す）。入校証なしの unknown は null
     */
    public static function rejected(FaceMatchOutcome $match, ?Student $cardOwner): CheckinReply
    {
        $status = $match->status;
        $message = match ($status) {
            FaceMatchStatus::Spoof => '写真や画面ではなく、本人がカメラの前に立ってください。',
            FaceMatchStatus::Mismatch => "入校証の持ち主（{$cardOwner?->name} さん）の顔と一致しませんでした。",
            FaceMatchStatus::Unknown => 'いまの授業の受講者と一致しませんでした。', // 候補（受講者とそのそっくりさん）の中だけで照合する
            FaceMatchStatus::Replay => '本人を確認できませんでした。カメラの正面に立って、もう一度お願いします。',
            FaceMatchStatus::ChallengeFailed => $match->challengeFailure?->message() ?? '確認できませんでした。もう一度お願いします。',
            FaceMatchStatus::Matched => throw new \LogicException('一致したときは rejected() を使わない'),
        };

        return CheckinReply::of($status->toCheckinResult(), $message, $cardOwner);
    }

    /**
     * 受付の画面に返す生徒の情報（画面に出す名前とクラスだけ。学籍番号は返さない）
     * 管理画面の照合テストは学籍番号も出すので、そちらは Admin\FaceMatchController::summary() を使う
     *
     * @return array{id: int, name: string, class_name: string|null}
     */
    public static function student(Student $student): array
    {
        return [
            'id' => $student->id, // 画面が「同じ人の記録済み」を続けて出さないために使う
            'name' => $student->name,
            'class_name' => $student->currentEnrollment?->schoolClass?->name,
        ];
    }

    /**
     * 「出席」、または授業が2つ以上なら「1限 遅刻・2限 出席」
     *
     * @param  list<array{slot: LessonSlot, attendance: Attendance}>  $rows
     */
    private static function statusLabel(array $rows, bool $several): string
    {
        return implode('・', array_map(
            static fn (array $row): string => ($several ? "{$row['slot']->period}限 " : '').$row['attendance']->statusLabel(),
            $rows,
        ));
    }

    /**
     * 「ITパスポート対策（1限）・数学（2限）」
     *
     * @param  list<array{slot: LessonSlot, attendance: Attendance}>  $rows
     */
    private static function lessonLabel(array $rows): string
    {
        return implode('・', array_map(
            static fn (array $row): string => "{$row['slot']->subject->name}（{$row['slot']->period}限）",
            $rows,
        ));
    }
}
