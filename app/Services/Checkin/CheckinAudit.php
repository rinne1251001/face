<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Logging\SensitiveText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * 受付の監査ログ（config/logging.php の checkin チャネル。storage/logs/checkin-日付.log）
 *   照合ログ（match_logs）に残らない「断った受付」を残す。偽の値を送り続けられていないかを、あとから調べるため
 *   残すもの：理由・端末（camera_id / teacher_id / remote_link_id）・request_id・接続元の IP・使い捨ての値の先頭8文字
 *   教室のカメラ・先生の受付で断った受付（受付時間の外・受講者でない・一時停止中・期限切れ など）は refused() で、
 *   かざした・写した時刻と届いた時刻も残す（端末の「記録されなかった受付」の一覧は、数日たつかログアウトすると消えるため）
 *   出席URL（App\Models\RemoteLink）で断った受付（キーワード・学籍番号の間違い、受講者でない、顔が一致しない など）は、
 *   remoteRejected() で、接続元の IP とブラウザも残す
 *   書けなかったとき（ファイルを開けない・ディスクがいっぱい など）は、受付は止めずに、PHP のエラーログに残す（write()）
 *   残さないもの：顔の特徴量・入校証の IDm・生徒の名前（生徒は ID だけ）・使い捨ての値の全体（値そのものは秘密ではないが、ログから使い回せないように）
 */
final readonly class CheckinAudit
{
    public function __construct(private LoggerInterface $logger) {}

    /**
     * 使い捨ての値・動作が合わずに断った（MatchFace の 1.）
     *
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    public function challengeFailed(ChallengeFailure $failure, string $requestId, array $source, ?string $nonce, ?string $ip): void
    {
        $this->write('checkin.challenge_failed', [
            'reason' => $failure->value,
            'request_id' => $requestId,
            ...$source,
            'ip' => $ip,
            'nonce_prefix' => $nonce === null ? null : substr($nonce, 0, 8),
        ]);
    }

    /**
     * 教室のカメラ・先生の受付で、出席を記録しないで断った（AnswersCheckin::answer()）
     *
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    public function refused(CheckinResult $result, string $requestId, array $source, OccurredAt $occurred, ?int $studentId, ?string $ip): void
    {
        $this->write('checkin.refused', [
            'result' => $result->value,
            'request_id' => $requestId,
            ...$source,
            'student_id' => $studentId,
            ...self::times($occurred),
            'ip' => $ip,
        ]);
    }

    /**
     * 同じ request_id が、別の受付で使われていた（409。ResolveCardTouch・MatchFace）
     *
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    public function requestIdConflict(string $requestId, array $source, OccurredAt $occurred, ?int $studentId): void
    {
        $this->write('checkin.request_id_conflict', [
            'request_id' => $requestId,
            ...$source,
            'student_id' => $studentId,
            ...self::times($occurred),
        ]);
    }

    /**
     * まだ使われていない値が多すぎて、使い捨ての値を発行できなかった（ChallengeIssuer::issue()）
     *   続くようなら、返事が届いていない（回線・端末の保存の問題）か、値をためこもうとしている
     *
     * @param  array{teacher_id: int}|array{camera_id: int}|array{remote_link_id: int}  $source
     */
    public function challengeLimitReached(array $source, int $unused, ?string $ip): void
    {
        $this->write('checkin.challenge_limit_reached', [
            ...$source,
            'unused' => $unused,
            'ip' => $ip,
        ]);
    }

    /**
     * 出席URLで断った（RemoteCheckinController）
     *   学籍番号は、生徒がわかったとき（学籍番号とキーワードが合ったあと）だけ生徒の ID で残す。間違った学籍番号・キーワードそのものは残さない
     *
     * @param  string  $reason  invalid（学籍番号かキーワードが違う）・closed・no_lesson・not_enrolled・restart・busy、または顔認証の結果（mismatch・spoof・replay・challenge_failed）
     */
    public function remoteRejected(string $reason, int $remoteLinkId, ?int $studentId, ?string $ip, ?string $userAgent): void
    {
        $this->write('checkin.remote_rejected', [
            'reason' => $reason,
            'remote_link_id' => $remoteLinkId,
            'student_id' => $studentId,
            'ip' => $ip,
            'user_agent' => $userAgent,
        ]);
    }

    /**
     * 管理者が、出席URLの回数制限を緩めた・もとに戻した（Admin\RemoteLinkController）
     *
     * @param  CarbonImmutable|null  $until  いつまで緩めるか（null なら、もとに戻した）
     */
    public function remoteLimitRelief(int $remoteLinkId, ?int $adminId, ?CarbonImmutable $until, ?string $ip): void
    {
        $this->write('checkin.remote_limit_relief', [
            'remote_link_id' => $remoteLinkId,
            'admin_id' => $adminId,
            'until' => $until?->toIso8601String(),
            'ip' => $ip,
        ]);
    }

    /**
     * 監査ログに書く。書けなくても、例外は外に出さない
     *   外に出すと、断った受付の返事が 500 になり、端末がサーバーの不調とみなして送り直し続ける（結果も画面に出ない）
     *   代わりに、PHP のエラーログ（PHP-FPM の error_log など。このアプリのログとは別の書き先）へ、同じ中身を残す
     *
     * @param  array<string, mixed>  $context
     */
    private function write(string $event, array $context): void
    {
        try {
            $this->logger->warning($event, $context);
        } catch (Throwable $e) {
            $line = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $reason = Str::before($e->getMessage(), "\n"); // 2行目からは、書こうとした中身の繰り返し（Monolog）
            error_log(SensitiveText::redact("受付の監査ログに書けませんでした（{$reason}）：{$event} {$line}"));
        }
    }

    /**
     * かざした・写した時刻と、サーバーに届いた時刻
     *
     * @return array{captured_at: string, client_captured_at: string|null, received_at: string, time_source: string}
     */
    private static function times(OccurredAt $occurred): array
    {
        return [
            'captured_at' => $occurred->at->toIso8601String(),
            'client_captured_at' => $occurred->clientCapturedAt?->toIso8601String(),
            'received_at' => $occurred->receivedAt->toIso8601String(),
            'time_source' => $occurred->source->value,
        ];
    }
}
