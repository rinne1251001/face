<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceVector;
use App\Services\Face\LivenessCheck;

/**
 * 顔認証の受付で、先生の画面と教室のカメラに共通の部分。
 *   1. なりすまし対策（LivenessCheck）
 *   2. 照合（入校証あり：持ち主と受講者だけ verify ／ 入校証なし：identify）
 *   3. 照合ログ（request_id で冪等。同じ受付の再送では行を増やさない）
 * どの授業を記録するか（受講者か・受付時間か・教室はどこか）は、呼ぶ側が決める。
 */
final readonly class MatchFace
{
    public function __construct(
        private FaceIndex $index,
        private LivenessCheck $liveness,
    ) {}

    /**
     * @param  Student|null  $cardOwner  入校証の持ち主（入校証を使わない受付なら null）
     * @param  list<int>  $rivalIds  入校証ありのとき、持ち主と比べる相手（持ち主は含めない）
     * @param  array{teacher_id: int}|array{camera_id: int}  $source  だれの受付か（照合ログに入れる）
     */
    public function handle(FaceSubmission $face, ?Student $cardOwner, array $rivalIds, array $source): FaceMatchOutcome
    {
        $scores = ['real_score' => $face->real, 'live_score' => $face->live];

        if (! $this->liveness->passes($face->real, $face->live)) {
            $log = MatchLog::query()->createOrFirst(
                ['request_id' => $face->requestId],
                ['student_id' => $cardOwner?->id, 'accepted' => false, 'spoof' => true, 'model_version' => $face->modelVersion]
                    + $scores + $source,
            );

            return new FaceMatchOutcome(FaceMatchStatus::Spoof, null, $log);
        }

        $query = FaceVector::normalize($face->embedding);
        $result = $cardOwner !== null
            ? $this->index->verify($cardOwner, $query, $rivalIds)
            : $this->index->identify($query);

        $log = MatchLog::query()->createOrFirst(
            ['request_id' => $face->requestId],
            $result->toLogAttributes() + $scores + ['model_version' => $face->modelVersion] + $source,
        );

        if (! $result->accepted || $result->bestStudentId === null) {
            return new FaceMatchOutcome($cardOwner !== null ? FaceMatchStatus::Mismatch : FaceMatchStatus::Unknown, null, $log);
        }

        // 入校証あり：verify は持ち主かどうかだけを判定する ／ 入校証なし：いちばん近かった生徒
        $student = $cardOwner ?? Student::with('currentEnrollment.schoolClass')->find($result->bestStudentId);

        return $student === null
            ? new FaceMatchOutcome(FaceMatchStatus::Unknown, null, $log) // 照合のあとに削除された
            : new FaceMatchOutcome(FaceMatchStatus::Matched, $student, $log);
    }
}