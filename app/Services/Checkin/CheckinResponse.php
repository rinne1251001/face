<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Actions\Checkin\FaceMatchStatus;
use App\Models\Attendance;
use App\Models\Student;

// 受付の結果（CheckinOutcome）を、画面に返す JSON の中身にする
//   status_label … 「出席」「遅刻」。授業が2つ以上のときは「1限 遅刻・2限 出席」
//   lesson_label … 受付結果の表の「授業」の欄（例：ITパスポート対策（1限））
//   今回記録した授業と、先に記録済みだった授業が混ざったときは、status_label・lesson_label は今回記録した分だけにし、
//   message に両方を並べる（画面の案内は「◯◯を記録しました」なので、記録済みの分を混ぜない）
final class CheckinResponse
{
    /** @return array<string, mixed> */
    public static function from(CheckinOutcome $outcome): array
    {
        $student = $outcome->student;
        $result = $outcome->result();

        // どの授業も受付時間の外だった（受付時間の境目をまたいだとき）。「記録済み」とは言わない
        if ($result === CheckinResult::Closed) {
            return [
                'result' => $result->value,
                'student' => self::student($student),
                'message' => '受付時間外です。出席は記録していません。',
            ];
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

        return [
            'result' => $result->value,
            'student' => self::student($student),
            'status_label' => $statusLabel,
            'lesson_label' => $lessonLabel,
            'message' => $message,
        ];
    }

    /**
     * 顔認証で記録まで進まなかったときの返事（MatchFace の結果が Matched 以外）
     *   spoof・mismatch のときは入校証の持ち主を返す（画面が名前を出す）。入校証なしの unknown は null
     *
     * @return array{result: string, student: array{id: int, name: string, class_name: string|null}|null, message: string}
     */
    public static function rejected(FaceMatchStatus $status, ?Student $cardOwner): array
    {
        return [
            'result' => $status->value,
            'student' => $cardOwner !== null ? self::student($cardOwner) : null,
            'message' => match ($status) {
                FaceMatchStatus::Spoof => '写真や画面ではなく、本人がカメラの前に立ってください。',
                FaceMatchStatus::Mismatch => "入校証の持ち主（{$cardOwner?->name} さん）の顔と一致しませんでした。",
                FaceMatchStatus::Unknown => '登録されている生徒と一致しませんでした。',
                FaceMatchStatus::Matched => throw new \LogicException('一致したときは rejected() を使わない'),
            },
        ];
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