<?php

declare(strict_types=1);

namespace App\Actions\Checkin;

use App\Exceptions\RequestIdConflict;
use App\Models\MatchLog;
use App\Models\Student;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\OccurredAt;
use App\Services\Face\FaceIndex;
use App\Services\Face\LivenessCheck;
use App\Services\Face\ReplayGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 顔認証の受付で、先生の画面と教室のカメラに共通の部分。
 *   0. 同じ request_id の照合ログがあれば、照合し直さずにその結果を使う（再送）。
 *      ただし、次のどれかに当てはまれば 409（RequestIdConflict。端末は「記録されなかった受付」に残す）
 *        ・別の端末（カメラ・先生・出席URL）や、別の入校証（出席URLでは、別の生徒）の受付で使われた request_id
 *        ・最初の送信と、特徴量（fingerprint）か使い捨ての値（challenge_nonce）が違う
 *        ・最初の送信と日付が違う・最初の送信から max_delayed_seconds より後に届いた
 *      （古い request_id に別の特徴量を付けて送り直し、照合・使い捨ての値・なりすまし対策を飛ばして出席にするのを防ぐ。
 *        端末の送信ボックスは、送り直しのときに同じ中身をそのまま送るので、正規の再送はすべての条件を満たす）
 *   1. サーバーが発行した使い捨ての値と動作（ChallengeIssuer）。断ったときは、受付の監査ログに残す（CheckinAudit。照合ログは書かない）
 *   2. なりすまし対策（LivenessCheck）
 *   3. 照合（入校証あり：持ち主と、比べる相手 verify ／ 入校証なし：候補の中だけ identifyAmong。どちらも全校では探さない）
 *      出席URLは、学籍番号の生徒を「入校証の持ち主」として渡す（その生徒の顔とだけ比べる verify）
 *      候補・比べる相手は、呼ぶ側が決める（いまの授業の受講者と、そのそっくりさん。FaceLookalikes::withLookalikes()）
 *   4. 特徴量の使い回し（ReplayGuard）
 *   5. 照合ログ（request_id で冪等。同じ受付の再送では行を増やさない。特徴量の指紋・使い捨ての値・写した時刻も残す）
 *      本人と認めた送信の特徴量（使い回しの検知に使う）も、照合ログと同じトランザクションで残す
 *      出席URLでは、送ってきた端末の IP アドレス・ブラウザ・端末の目印も残す（$client。断った照合も含めて、監査のため）
 * どの授業を記録するか（受講者か・受付時間か・教室はどこか）は、呼ぶ側が決める。
 */
final readonly class MatchFace
{
    public function __construct(
        private FaceIndex $index,
        private LivenessCheck $liveness,
        private ReplayGuard $replay,
        private ChallengeIssuer $challenges,
        private CheckinTime $time,
        private CheckinAudit $audit,
    ) {}

    /**
     * 同じ request_id の送信が、すでにこの端末から届いていたか（照合ログがある）
     *   返事だけが回線で失われて、端末が送り直した受付。最初の送信は受け付けてよいと確かめたあとで照合しているので、
     *   そのあとで一時停止・受付の方法の切り替えがあっても、断らずに handle() の手順 0（再送）に進めてよい
     *   （Camera\MatchController::store()。中身が最初の送信と同じかは、手順 0 の fromExistingLog() が確かめる）
     *
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    public function wasReceived(string $requestId, array $source): bool
    {
        return $this->firstReceivedAt($requestId, $source) !== null;
    }

    /**
     * 同じ request_id の最初の送信が、この端末から届いた時刻（届いていなければ null）
     *   出席URLは、判定に使う時刻がサーバーに届いた時刻なので、送り直しが受付時間を過ぎて届いても、
     *   最初の送信が届いた時刻で判定し直す（RemoteCheckinController::store()。記録できていたのに「受付は終わりました」と出さないように）
     *
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    public function firstReceivedAt(string $requestId, array $source): ?CarbonImmutable
    {
        $log = MatchLog::query()->where('request_id', $requestId)->first();

        return $log !== null && $log->isFrom($source) && $log->created_at !== null
            ? CarbonImmutable::instance($log->created_at)
            : null;
    }

    /**
     * #[\NoDiscard] … 戻り値（照合の結果）を使わずに呼ぶと、PHP 8.5 が警告を出す（一致したかを見落とさないように）
     *
     * @param  Student|null  $cardOwner  入校証の持ち主（入校証を使わない受付なら null。出席URLは、学籍番号の生徒）
     * @param  list<int>  $candidateIds  入校証あり：持ち主と比べる相手（持ち主は含めない）／入校証なし：照合する候補（この中にいなければ unknown）
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source  だれの受付か（照合ログに入れる）
     * @param  array{ip_address?: string|null, user_agent?: string|null, device_hash?: string|null}  $client  照合ログに残す、送ってきた端末の情報（出席URLのときだけ渡す）
     */
    #[\NoDiscard('照合の結果（status）を見ないと、本人か確かめずに記録してしまいます')]
    public function handle(FaceSubmission $face, ?Student $cardOwner, array $candidateIds, array $source, OccurredAt $occurred, array $client = []): FaceMatchOutcome
    {
        $submission = new SubmissionBinding($this->replay->fingerprint($face->embedding), $face->challengeNonce, $occurred);

        // 0. 再送：照合し直さない（照合し直すと、索引が変わったときなどに、最初の返事と違う結果になりうる）
        //    最初の送信と同じ中身・同じ日・期限内の再送だけを通す（fromExistingLog()）
        $existing = MatchLog::query()->where('request_id', $face->requestId)->first();
        if ($existing !== null) {
            return $this->fromExistingLog($existing, $cardOwner, $source, $submission);
        }

        // 1. 使い捨ての値と動作（照合する前に断る。照合ログは書かず、受付の監査ログに残す）
        $challenge = $this->challenges->consume($face->challengeNonce, $face->challengeAction, $face->requestId, $source, $occurred);
        if (! $challenge->passed()) {
            $this->audit->challengeFailed($challenge->failure, $face->requestId, $source, $face->challengeNonce, $face->ip);

            return new FaceMatchOutcome(FaceMatchStatus::ChallengeFailed, null, null, $challenge->failure);
        }

        $scores = ['real_score' => $face->real, 'live_score' => $face->live, 'model_version' => $face->modelVersion] + $client;
        $binding = $submission->toLogAttributes();

        // 2. なりすまし対策（だれの入校証で試されたかを残すため、照合ログは書く）
        if (! $this->liveness->passes($face->real, $face->live)) {
            return $this->log(
                $face,
                ['student_id' => $cardOwner?->id, 'accepted' => false, 'spoof' => true] + $scores + $binding + $source,
                FaceMatchStatus::Spoof,
                $cardOwner,
                $source,
                $submission,
            );
        }

        // 3. 照合（特徴量は、FormRequest で形を確かめて長さ1にそろえてある。NormalizesEmbedding）
        $query = $face->embedding;
        $result = $cardOwner !== null
            ? $this->index->verify($cardOwner, $query, $candidateIds)
            : $this->index->identifyAmong($candidateIds, $query);

        // 4. 使い回し：照合の相手（入校証の持ち主、またはいちばん近かった生徒）の過去の送信と比べる
        $targetId = $cardOwner !== null ? $cardOwner->id : $result->bestStudentId;
        $replayed = fn (): FaceMatchOutcome => $this->log(
            $face,
            ['accepted' => false, 'replay' => true] + $result->toLogAttributes() + $scores + $binding + $source,
            FaceMatchStatus::Replay,
            $cardOwner,
            $source,
            $submission,
        );
        if ($targetId !== null && $this->replay->isReplay($targetId, $query, $face->requestId)) {
            return $replayed();
        }

        // 5. 照合ログと、次からの使い回しの検知に使う特徴量
        //    本人と認めた送信だけ残す（一致しなかった撮り直しどうしを、使い回しと取り違えないように）
        //    2つは1つのトランザクションにする（照合ログだけが残って止まると、その特徴量は、あとで使い回されても見つけられない）
        //    トランザクションの最初の SQL が INSERT なので、一意制約違反のあとの読み直しでも、先に確定した行が読める
        //    同じ特徴量が、別の request_id で同時に届いたとき：4. の確認は両方とも通るが、特徴量は (student_id, fingerprint) で
        //    1回しか残せないので、あとから書いたほうが一意制約違反になる（照合ログも取り消される）。使い回しとして断る
        try {
            $log = DB::transaction(function () use ($face, $query, $result, $scores, $binding, $source): MatchLog {
                $log = MatchLog::query()->createOrFirst(
                    ['request_id' => $face->requestId],
                    $result->toLogAttributes() + $scores + $binding + $source,
                );
                if ($log->wasRecentlyCreated && $log->accepted && $log->student_id !== null) {
                    $this->replay->remember($log->student_id, $query, $face->requestId, $log->id);
                }

                return $log;
            });
        } catch (UniqueConstraintViolationException) {
            return $replayed();
        }
        if (! $log->wasRecentlyCreated) {
            // 同じ request_id の受付が、同時に先に書いた（再送が重なった）
            return $this->fromExistingLog($log, $cardOwner, $source, $submission);
        }

        return $this->outcomeOf($log, $cardOwner);
    }

    /**
     * 断ったときの照合ログを書いて、結果を返す（同じ request_id のログが先にあれば、そちらの結果）
     *
     * @param  array<string, mixed>  $attributes
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    private function log(
        FaceSubmission $face,
        array $attributes,
        FaceMatchStatus $status,
        ?Student $cardOwner,
        array $source,
        SubmissionBinding $submission,
    ): FaceMatchOutcome {
        $log = MatchLog::query()->createOrFirst(['request_id' => $face->requestId], $attributes);

        return $log->wasRecentlyCreated
            ? new FaceMatchOutcome($status, null, $log)
            : $this->fromExistingLog($log, $cardOwner, $source, $submission);
    }

    /**
     * 同じ request_id の照合ログから、最初の受付と同じ結果を返す
     * 別の端末（カメラ・先生）・別の入校証の受付で使われた request_id や、最初の送信と同じ受付の送り直しでなければ 409
     *
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    private function fromExistingLog(MatchLog $log, ?Student $cardOwner, array $source, SubmissionBinding $submission): FaceMatchOutcome
    {
        $sameOwner = $cardOwner === null || $log->student_id === $cardOwner->id;
        if (! $log->isFrom($source) || ! $sameOwner || ! $this->isResendOf($log, $submission)) {
            $this->audit->requestIdConflict((string) $log->request_id, $source, $submission->occurred, $cardOwner?->id);
            throw new RequestIdConflict;
        }

        return $this->outcomeOf($log, $cardOwner);
    }

    /**
     * 最初の送信の送り直しか
     *   ・最初の送信（照合ログ）と同じ日に起きた受付で、最初の送信が届いてから max_delayed_seconds 以内に届いた
     *   ・特徴量の指紋（HMAC）と、使い捨ての値が同じ
     *   この列を足す前の照合ログ（fingerprint が null）は、送り直しとはみなさない
     */
    private function isResendOf(MatchLog $log, SubmissionBinding $submission): bool
    {
        if ($log->created_at === null || $log->fingerprint === null) {
            return false;
        }

        $loggedAt = CarbonImmutable::instance($log->created_at);
        $fresh = $loggedAt->gte($submission->occurred->receivedAt->subSeconds($this->time->maxDelayedSeconds()))
            && $loggedAt->isSameDay($submission->occurred->at);

        return $fresh
            && hash_equals($log->fingerprint, $submission->fingerprint)
            && $log->challenge_nonce === $submission->challengeNonce;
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
