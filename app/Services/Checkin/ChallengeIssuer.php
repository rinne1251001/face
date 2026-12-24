<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Casts\MillisecondDateTime;
use App\Models\CheckinChallenge;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 受付ごとにサーバーが発行する使い捨ての値（nonce）と、顔認証のときに求める動作（config/school.php の checkin.challenge）
 *   ・端末は回線が切れても受付を続けられるよう、pool_size 個までためておき（batch 個ずつもらう）、顔認証1回につき1つ使う
 *   ・ログインごとに、まだ使われていない値は max_unused 個までしか発行しない（セッションを盗まれても、表をふくらませられないように）
 *     ログインは、セッションに入れた目印（loginKey()）で見分ける。同じ先生でも、ログインし直せば 0 から数える
 *     （ログアウトするとブラウザにためた値は消えるが、サーバーでは期限まで「まだ使われていない値」に数えられるため、
 *       先生ごとに数えると、ログアウトとログインを繰り返すうちに上限に届いて、値をもらえなくなる）
 *     同じ端末の補充が同時に来ても上限を超えないように、端末（カメラ・先生）の行をロックしてから数えて発行する
 *   ・補充は冪等：端末は、返事が届くまで同じ batch_id で送り直す。同じ batch_id の値がもうあれば、新しく発行せずに同じ値を返す
 *     （返事だけが回線で失われると、だれも持っていない値が期限まで「まだ使われていない値」に数えられ、
 *       くり返すうちに上限に届いて、顔認証の受付が止まってしまうため）
 *   ・ログアウトしたら、そのログインに出した、まだ使われていない値を失効させる（revokeLogin()）
 *     ほかの端末・ほかのログインに出した値はそのまま使える（教室のタブレットの受付を止めない）
 *   ・発行したカメラ（または先生・出席URL）だけが使える。顔を撮った時刻が、発行から ttl_seconds 秒のうちでなければ断る
 *   ・出席URL（App\Models\RemoteLink）では、学籍番号とキーワードが合ったときに1つだけ発行する（issue() の $limit）
 *     ログインの目印は、生徒のブラウザのセッションに入れる（loginKey() の 'remote'）
 *   ・使ったら request_id を入れる。同じ request_id の再送は通し、別の受付での使い回しは断る
 *   ・求める動作（首を左右に向ける・うなずく）ができたかは、端末（face-checkin.js）が確かめる。
 *     サーバーは「発行した動作と、端末が終えたと言う動作が同じか」だけを確かめる
 */
final readonly class ChallengeIssuer
{
    // ログインごとの目印を入れておくセッションの名前（後ろにガード名を付ける。先生と管理者は同じセッションを使うため）
    //   セッションID は、同じブラウザで管理者としてログインしたときなどにも変わるので使わない（目印はセッションの中身なので、変わっても引き継がれる）
    private const LOGIN_KEY = 'checkin_challenge_login.';

    /** @param  list<string>  $actions */
    public function __construct(
        private bool $enabled,
        private int $ttlSeconds,
        private int $batch,
        private array $actions,
        private int $captureGraceSeconds, // 発行より何秒前に撮った顔まで受け付けるか（入校証をかざしたあとで、値をもらい足したとき）
        private int $poolSize,            // 端末にためておく数（画面の data-challenge-pool で face-checkin.js に渡す）
        private int $maxUnused,           // ログインごとに、まだ使われていない値をいくつまで発行するか
    ) {}

    public function enabled(): bool
    {
        return $this->enabled && $this->actions !== [];
    }

    // 端末にためておく数（受付の画面に渡す）
    public function poolSize(): int
    {
        return $this->poolSize;
    }

    /**
     * このログインの目印（セッションになければ作って入れる）。issue() に渡す
     *   ログインのたびに作り直す必要はない：ログアウトすると revokeLogin() で消えるので、次のログインで新しく作られる
     *   ログアウトしないでセッションが切れたときも、新しいセッションには目印がないので、新しく作られる
     *
     * @param  string  $guard  'teacher'・'camera'、または出席URLの 'remote'（生徒のブラウザのセッション）
     */
    public function loginKey(Session $session, string $guard): string
    {
        $key = $session->get(self::LOGIN_KEY.$guard);
        if (is_string($key) && $key !== '') {
            return $key;
        }

        $key = bin2hex(random_bytes(16));
        $session->put(self::LOGIN_KEY.$guard, $key);

        return $key;
    }

    /**
     * まとめて発行する
     *   まだ使われていない値は、このログイン（$loginKey）に出した分だけを数える
     *   上限（max_unused）に届いていて1つも発行できなければ、limitReached が true（呼ぶ側が、返事と監査ログに理由を出す）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $owner
     * @param  string  $loginKey  このログインの目印（loginKey()）
     * @param  int|null  $limit  発行する数の上限（省くと batch 個。出席URLは1回の受付に1つ）
     * @param  string|null  $batchId  この補充のキー（端末が作る UUID。送り直しでも同じ値）。出席URLは1つずつなので使わない（null）
     */
    public function issue(array $owner, string $loginKey, CarbonImmutable $now, ?int $limit = null, ?string $batchId = null): ChallengeBatch
    {
        if (! $this->enabled()) {
            return new ChallengeBatch([]);
        }

        // 数えてから発行するまでの間に、同じ端末のほかの補充が発行しないように、端末の行をロックする
        //   （ロックするのはその端末の1行だけ。ログインの確認などの読み取りは待たされない）
        return DB::transaction(function () use ($owner, $loginKey, $now, $limit, $batchId): ChallengeBatch {
            $this->lockOwner($owner);

            // このログインに出した、まだ使われていない（期限も切れていない）値が多すぎるときは、発行する数を減らす（0 個のこともある）
            //   索引 checkin_challenges_camera_unused_index・checkin_challenges_teacher_unused_index・checkin_challenges_remote_unused_index で数える
            $waiting = fn (): Builder => $this->ownedBy(CheckinChallenge::query(), $owner)
                ->where('login_key', $loginKey)
                ->whereNull('request_id')
                ->where('expires_at', '>', MillisecondDateTime::format($now));
            $unused = $waiting()->count();

            // 同じ補充の送り直し（返事が端末に届かなかった）：前と同じ値を返す。まだ使われていない値は増えない
            if ($batchId !== null) {
                $issued = $waiting()->where('batch_id', $batchId)->orderBy('id')->get();
                if ($issued->isNotEmpty()) {
                    return new ChallengeBatch(array_values($issued->map(self::present(...))->all()), $unused);
                }
            }

            $count = min($limit ?? $this->batch, max(0, $this->maxUnused - $unused));
            if ($count === 0) {
                return new ChallengeBatch([], $unused, limitReached: true);
            }

            $expiresAt = $now->addSeconds($this->ttlSeconds);
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'nonce' => bin2hex(random_bytes(32)),
                    'action' => $this->actions[random_int(0, count($this->actions) - 1)],
                    'camera_id' => $owner['camera_id'] ?? null,
                    'teacher_id' => $owner['teacher_id'] ?? null,
                    'remote_link_id' => $owner['remote_link_id'] ?? null,
                    'login_key' => $loginKey,
                    'batch_id' => $batchId,
                    'issued_at' => MillisecondDateTime::format($now), // insert() はキャストを通らない
                    'expires_at' => MillisecondDateTime::format($expiresAt),
                ];
            }
            CheckinChallenge::query()->insert($rows);

            return new ChallengeBatch(array_map(static fn (array $row): array => [
                'nonce' => $row['nonce'],
                'action' => $row['action'],
                'expires_at' => $expiresAt->toIso8601ZuluString('millisecond'),
            ], $rows), $unused + $count);
        });
    }

    /** @return array{nonce: string, action: string, expires_at: string} 端末に返す形 */
    private static function present(CheckinChallenge $challenge): array
    {
        return [
            'nonce' => $challenge->nonce,
            'action' => $challenge->action,
            'expires_at' => $challenge->expires_at->toIso8601ZuluString('millisecond'),
        ];
    }

    /**
     * ログアウトのとき：このログインに出した、まだ使われていない値を失効させて、目印をセッションから消す。失効させた数を返す
     *   ログアウトの前（ガードの logout() を呼ぶ前）に呼ぶ
     *   ほかの端末・ほかのログインに出した値はそのまま（教室のタブレットなどの受付は止めない）
     *   行は消さずに、期限を今にする（あとから記録をたどれるように。期限切れの値は、retention_days 日たったら消える）
     *   今より前に撮った顔の受付（ログアウトの前に端末にためた受付）は、期限の中なので、もし届いても受け付ける（consume()）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $owner
     * @param  string  $guard  'teacher' または 'camera'（loginKey() と同じ）
     */
    public function revokeLogin(array $owner, Session $session, string $guard, CarbonImmutable $now): int
    {
        $key = $session->pull(self::LOGIN_KEY.$guard);
        if (! is_string($key) || $key === '') {
            return 0; // このログインでは、値をもらっていない
        }

        return $this->ownedBy(CheckinChallenge::query(), $owner)
            ->where('login_key', $key)
            ->whereNull('request_id')
            ->where('expires_at', '>', MillisecondDateTime::format($now))
            ->update(['expires_at' => MillisecondDateTime::format($now)]);
    }

    /**
     * 値を発行する端末（カメラ・先生）の行をロックする（トランザクションが終わるまで）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $owner
     */
    private function lockOwner(array $owner): void
    {
        [$table, $id] = match (true) {
            isset($owner['camera_id']) => ['cameras', $owner['camera_id']],
            isset($owner['teacher_id']) => ['teachers', $owner['teacher_id']],
            default => ['remote_links', $owner['remote_link_id']],
        };

        DB::table($table)->where('id', $id)->lockForUpdate()->value('id');
    }

    /**
     * その端末（カメラ・先生・出席URL）に出した値だけに絞る（ほかの種類の列は空）
     *
     * @param  Builder<CheckinChallenge>  $query
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $owner
     * @return Builder<CheckinChallenge>
     */
    private function ownedBy(Builder $query, array $owner): Builder
    {
        return $query
            ->where('camera_id', $owner['camera_id'] ?? null)
            ->where('teacher_id', $owner['teacher_id'] ?? null)
            ->where('remote_link_id', $owner['remote_link_id'] ?? null);
    }

    /**
     * 使う（確かめて、この受付の request_id を入れる）
     *   結果は ChallengeCheck（passed() が false なら、failure に理由）。成功も値で返すので、戻り値を見ないと先へ進めない
     *   #[\NoDiscard] … 戻り値を使わずに呼ぶと、PHP 8.5 が警告を出す（確認の結果を見落とさないように）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $owner
     */
    #[\NoDiscard('使い捨ての値の確認結果（passed()）を見ないと、確認を飛ばしてしまいます')]
    public function consume(?string $nonce, ?string $action, string $requestId, array $owner, OccurredAt $occurred): ChallengeCheck
    {
        if (! $this->enabled()) {
            return ChallengeCheck::ok();
        }
        if ($nonce === null || $action === null) {
            return ChallengeCheck::failed(ChallengeFailure::Missing);
        }

        $challenge = $this->ownedBy(CheckinChallenge::query(), $owner)
            ->where('nonce', $nonce)
            ->first();
        if ($challenge === null) {
            return ChallengeCheck::failed(ChallengeFailure::Unknown);
        }
        if (! hash_equals($challenge->action, $action)) {
            return ChallengeCheck::failed(ChallengeFailure::WrongAction);
        }

        // 顔を撮った時刻（端末の時刻。送られてこなければ届いた時刻）が、発行から期限までの間か
        //   入校証＋顔認証の captured_at は入校証をかざした時刻なので、かざしたあとで値をもらい足したときのために、
        //   発行より captureGraceSeconds 秒前までは受け付ける
        $capturedAt = $occurred->clientCapturedAt ?? $occurred->receivedAt;
        if ($capturedAt->lt($challenge->issued_at->subSeconds($this->captureGraceSeconds)) || $capturedAt->gt($challenge->expires_at)) {
            return ChallengeCheck::failed(ChallengeFailure::Expired);
        }

        // まだ使われていなければ、この受付で使う（同時に2つの受付が使おうとしても、入れられるのは片方だけ）
        $claimed = CheckinChallenge::query()
            ->whereKey($challenge->id)
            ->whereNull('request_id')
            ->update(['request_id' => $requestId, 'used_at' => MillisecondDateTime::format($occurred->receivedAt)]);
        if ($claimed === 1) {
            return ChallengeCheck::ok();
        }

        // 使われていた：同じ受付の再送なら通す
        $usedBy = CheckinChallenge::query()->whereKey($challenge->id)->value('request_id');

        return $usedBy === $requestId ? ChallengeCheck::ok() : ChallengeCheck::failed(ChallengeFailure::Used);
    }
}
