<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\OccurredAt;
use App\Services\Face\FaceIndex;
use App\Services\Face\LivenessCheck;
use App\Services\Face\ReplayGuard;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 顔認証の受付で、先生の画面と教室のカメラに共通の部分。
 *   0. 同じ request_id の照合ログがあれば、照合し直さずにその結果を使う（再送）。
 *      ただし、別の端末・別の入校証の受付で使われた request_id なら 409（ConflictHttpException）
 *   1. サーバーが発行した使い捨ての値と動作（ChallengeIssuer）
 *   2. なりすまし対策（LivenessCheck）
 *   3. 照合（入校証あり：持ち主と、比べる相手 verify ／ 入校証なし：候補の中だけ identifyAmong。どちらも全校では探さない）
 *      候補・比べる相手は、呼ぶ側が決める（いまの授業の受講者と、そのそっくりさん。FaceLookalikes::withLookalikes()）
 *   4. 特徴量の使い回し（ReplayGuard）
 *   5. 照合ログ（request_id で冪等。同じ受付の再送では行を増やさない）
 * どの授業を記録するか（受講者か・受付時間か・教室はどこか）は、呼ぶ側が決める。
 */
final readonly class MatchFace
{
    public function __construct(
        private FaceIndex $index,
        private LivenessCheck $liveness,
        private ReplayGuard $replay,
        private ChallengeIssuer $challenges,
    ) {}

    /**
     * @param  Student|null  $cardOwner  入校証の持ち主（入校証を使わない受付なら null）
     * @param  list<int>  $candidateIds  入校証あり：持ち主と比べる相手（持ち主は含めない）／入校証なし：照合する候補（この中にいなければ unknown）
     * @param  array{teacher_id: int}|array{camera_id: int}  $source  だれの受付か（照合ログに入れる）
     */
    public function handle(FaceSubmission $face, ?Student $cardOwner, array $candidateIds, array $source, OccurredAt $occurred): FaceMatchOutcome
    {
        // 0. 再送：照合し直さない（照合し直すと、索引が変わったときなどに、最初の返事と違う結果になりうる）
        $existing = MatchLog::query()->where('request_id', $face->requestId)->first();
        if ($existing !== null) {
            return $this->fromExistingLog($existing, $cardOwner, $source);
        }

        // 1. 使い捨ての値と動作（照合する前に断る。照合ログは書かない）
        $failure = $this->challenges->consume($face->challengeNonce, $face->challengeAction, $face->requestId, $source, $occurred);
        if ($failure !== null) {
            return new FaceMatchOutcome(FaceMatchStatus::ChallengeFailed, null, null, $failure);
        }

        $scores = ['real_score' => $face->real, 'live_score' => $face->live, 'model_version' => $face->modelVersion];

        // 2. なりすまし対策（だれの入校証で試されたかを残すため、照合ログは書く）
        if (! $this->liveness->passes($face->real, $face->live)) {
            return $this->log(
                $face,
                ['student_id' => $cardOwner?->id, 'accepted' => false, 'spoof' => true] + $scores + $source,
                FaceMatchStatus::Spoof,
                $cardOwner,
                $source,
            );
        }

        // 3. 照合（特徴量は、FormRequest で形を確かめて長さ1にそろえてある。NormalizesEmbedding）
        $query = $face->embedding;
        $result = $cardOwner !== null
            ? $this->index->verify($cardOwner, $query, $candidateIds)
            : $this->index->identifyAmong($candidateIds, $query);

        // 4. 使い回し：照合の相手（入校証の持ち主、またはいちばん近かった生徒）の過去の送信と比べる
        $targetId = $cardOwner !== null ? $cardOwner->id : $result->bestStudentId;
        if ($targetId !== null && $this->replay->isReplay($targetId, $query, $face->requestId)) {
            return $this->log(
                $face,
                ['accepted' => false, 'replay' => true] + $result->toLogAttributes() + $scores + $source,
                FaceMatchStatus::Replay,
                $cardOwner,
                $source,
            );
        }

        // 5. 照合ログ
        $log = MatchLog::query()->createOrFirst(['request_id' => $face->requestId], $result->toLogAttributes() + $scores + $source);
        if (! $log->wasRecentlyCreated) {
            // 同じ request_id の受付が、同時に先に書いた（再送が重なった）
            return $this->fromExistingLog($log, $cardOwner, $source);
        }

        // 次からの使い回しの検知に使う（本人と認めた送信だけ残す。一致しなかった撮り直しどうしを、使い回しと取り違えないように）
        if ($log->accepted && $log->student_id !== null) {
            $this->replay->remember($log->student_id, $query, $face->requestId, $log->id);
        }

        return $this->outcomeOf($log, $cardOwner);
    }

    /**
     * 断ったときの照合ログを書いて、結果を返す（同じ request_id のログが先にあれば、そちらの結果）
     *
     * @param  array<string, mixed>  $attributes
     * @param  array{teacher_id: int}|array{camera_id: int}  $source
     */
    private function log(FaceSubmission $face, array $attributes, FaceMatchStatus $status, ?Student $cardOwner, array $source): FaceMatchOutcome
    {
        $log = MatchLog::query()->createOrFirst(['request_id' => $face->requestId], $attributes);

        return $log->wasRecentlyCreated
            ? new FaceMatchOutcome($status, null, $log)
            : $this->fromExistingLog($log, $cardOwner, $source);
    }

    /**
     * 同じ request_id の照合ログから、最初の受付と同じ結果を返す
     * 別の端末（カメラ・先生）や、別の入校証の受付で使われた request_id なら 409
     *
     * @param  array{teacher_id: int}|array{camera_id: int}  $source
     */
    private function fromExistingLog(MatchLog $log, ?Student $cardOwner, array $source): FaceMatchOutcome
    {
        $sameSource = isset($source['camera_id'])
            ? $log->camera_id === $source['camera_id'] && $log->teacher_id === null
            : $log->teacher_id === $source['teacher_id'] && $log->camera_id === null;
        $sameOwner = $cardOwner === null || $log->student_id === $cardOwner->id;
        if (! $sameSource || ! $sameOwner) {
            throw new ConflictHttpException('この受付のキー（request_id）は、別の受付で使われています。ページを再読み込みしてください。');
        }

        return $this->outcomeOf($log, $cardOwner);
    }

    // 照合ログの内容から、結果を決める
    private function outcomeOf(MatchLog $log, ?Student $cardOwner): FaceMatchOutcome
    {
        if ($log->spoof) {
            return new FaceMatchOutcome(FaceMatchStatus::Spoof, null, $log);
        }
        if ($log->replay) {
            return new FaceMatchOutcome(FaceMatchStatus::Replay, null, $log);
        }
        if (! $log->accepted || $log->student_id === null) {
            return new FaceMatchOutcome($cardOwner !== null ? FaceMatchStatus::Mismatch : FaceMatchStatus::Unknown, null, $log);
        }

        // 入校証あり：verify は持ち主かどうかだけを判定する ／ 入校証なし：いちばん近かった生徒
        $student = $cardOwner ?? Student::with('currentEnrollment.schoolClass')->find($log->student_id);

        return $student === null
            ? new FaceMatchOutcome(FaceMatchStatus::Unknown, null, $log) // 照合のあとに削除された
            : new FaceMatchOutcome(FaceMatchStatus::Matched, $student, $log);
    }
}