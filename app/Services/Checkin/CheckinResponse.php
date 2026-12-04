<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Services\FaceMatcher;

// 受付の結果（CheckinOutcome）を、画面に返す JSON の中身にする
//   status_label … 「出席」「遅刻」。授業が2つ以上のときは「1限 遅刻・2限 出席」
//   lesson_label … 受付結果の表の「授業」の欄（例：ITパスポート対策（1限））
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
                'student' => FaceMatcher::summary($student),
                'message' => '受付時間外です。出席は記録していません。',
            ];
        }

        $rows = $result === CheckinResult::Recorded ? $outcome->recorded : $outcome->existing;
        $several = count($outcome->recorded) + count($outcome->existing) > 1;

        $statusLabel = implode('・', array_map(
            fn (array $row): string => ($several ? "{$row['slot']->period}限 " : '').$row['attendance']->statusLabel(),
            $rows,
        ));
        $lessonLabel = implode('・', array_map(
            fn (array $row): string => "{$row['slot']->subject->name}（{$row['slot']->period}限）",
            $rows,
        ));

        return [
            'result' => $result->value,
            'student' => FaceMatcher::summary($student),
            'status_label' => $statusLabel,
            'lesson_label' => $lessonLabel,
            'message' => $result === CheckinResult::Recorded
                ? "{$student->name} さんの{$lessonLabel}を「{$statusLabel}」で記録しました。"
                : "{$student->name} さんは{$lessonLabel}の記録済みです（{$statusLabel}）。",
        ];
    }
}