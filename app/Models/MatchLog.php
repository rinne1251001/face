<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\MillisecondDateTime;
use App\Enums\TimeSource;
use App\Models\Concerns\ReadsClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * 顔の照合ログ（照合するたびに1行。created_at だけ使う）
 *
 * @property int $id
 * @property string|null $request_id
 * @property int|null $student_id
 * @property int|null $second_student_id
 * @property string|null $pair_key 1位と2位の組み合わせ（pairKeyOf()。保存するときに自動で入る）
 * @property float|null $similarity
 * @property float|null $margin
 * @property float|null $real_score
 * @property float|null $live_score
 * @property bool $spoof
 * @property bool $replay
 * @property bool $accepted
 * @property string $model_version
 * @property int|null $teacher_id
 * @property int|null $camera_id
 * @property int|null $remote_link_id 出席URLでの照合なら、その出席URL（先生の受付・教室のカメラ・照合テストなら null）
 * @property string|null $ip_address 送ってきた端末の IP アドレス（出席URLでの照合だけ。監査のため）
 * @property string|null $user_agent 送ってきた端末のブラウザ（User-Agent の先頭 255 文字。出席URLでの照合だけ）
 * @property string|null $device_hash 送ってきた端末の目印（ブラウザが持つ端末ID を、出席URLごとに HMAC にしたもの。出席URLでの照合だけ）
 * @property string|null $fingerprint 送られた特徴量の HMAC（同じ request_id の再送が、最初の送信と同じ中身かを確かめる。MatchFace）
 * @property string|null $challenge_nonce その受付で使った使い捨ての値（再送の確認に使う。使わない設定なら null）
 * @property CarbonImmutable|null $captured_at 顔を写した（入校証をかざした）時刻（あとから届いた送信でも、写した時刻。照合テストは null）
 * @property TimeSource|null $time_source captured_at が、どの時刻か（端末の時刻・遅れて届いた端末の時刻・届いた時刻）
 * @property \Illuminate\Support\Carbon|null $created_at 照合した（最初の送信が届いた）時刻
 */
class MatchLog extends Model
{
    use MassPrunable;
    use ReadsClock; // clockNow()（prunable() の「いま」。受付と同じ時計）

    public const UPDATED_AT = null;

    protected $fillable = ['student_id', 'second_student_id', 'similarity', 'margin', 'real_score', 'live_score', 'spoof', 'replay', 'accepted', 'model_version', 'teacher_id', 'camera_id', 'remote_link_id', 'ip_address', 'user_agent', 'device_hash', 'request_id', 'fingerprint', 'challenge_nonce', 'captured_at', 'time_source'];

    // 特徴量の指紋と端末の目印は、画面や JSON に出さない（再送の確認・同じ端末の検知にだけ使う）
    protected $hidden = ['fingerprint', 'device_hash'];

    protected function casts(): array
    {
        return [
            'student_id' => 'integer',
            'second_student_id' => 'integer',
            'teacher_id' => 'integer',
            'camera_id' => 'integer',
            'remote_link_id' => 'integer',
            'accepted' => 'boolean',
            'real_score' => 'float',
            'live_score' => 'float',
            'spoof' => 'boolean',
            'replay' => 'boolean',
            'captured_at' => MillisecondDateTime::class, // ミリ秒まで残す
            'time_source' => TimeSource::class,
        ];
    }

    // 保存するたびに、1位と2位の組み合わせ（pair_key）を入れ直す（どの画面から作っても入るように）
    protected static function booted(): void
    {
        static::saving(static function (MatchLog $log): void {
            $first = $log->getAttribute('student_id');
            $second = $log->getAttribute('second_student_id');
            $log->pair_key = self::pairKeyOf(is_numeric($first) ? (int) $first : null, is_numeric($second) ? (int) $second : null);
        });
    }

    // 1位と2位の組み合わせ（入れ替わっても同じ値。2位がいなければ「1位-」。1位がいなければ null）
    public static function pairKeyOf(?int $first, ?int $second): ?string
    {
        return match (true) {
            $first === null => null,
            $second === null => "{$first}-",
            default => min($first, $second).'-'.max($first, $second),
        };
    }

    // 最も近かった生徒（該当者がいない・生徒が削除されたときは null）
    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    // 2番目に近かった生徒（margin の相手。登録が1人だけ・生徒が削除された・この列を足す前の照合なら null）
    /** @return BelongsTo<Student, $this> */
    public function secondStudent(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'second_student_id');
    }

    // 照合した教師（教室のカメラの受付・管理者の照合テストのときは null）
    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    // 照合した教室のカメラ（先生の受付・管理者の照合テストのときは null）
    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    // 照合した出席URL（出席URLでの照合でなければ null）
    /** @return BelongsTo<RemoteLink, $this> */
    public function remoteLink(): BelongsTo
    {
        return $this->belongsTo(RemoteLink::class);
    }

    // 画面表示用：だれの照合か（「山田先生」「301教室」「出席URL」「照合テスト」）
    //   出席URLは、消したあとも remote_link_id が null に戻るだけなので、IP アドレスが残っていれば出席URLとわかる
    public function sourceLabel(): string
    {
        return match (true) {
            $this->teacher !== null => "{$this->teacher->name}先生",
            $this->camera !== null => ($this->camera->classroom->name ?? '教室'),
            $this->remote_link_id !== null || $this->ip_address !== null => '出席URL',
            default => '照合テスト',
        };
    }

    /**
     * この端末の受付での照合か（教室のカメラ、先生の受付の画面、または出席URL。管理者の照合テストはどれでもない）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}|array{remote_link_id: int}  $source
     */
    public function isFrom(array $source): bool
    {
        $from = [
            'camera_id' => $this->camera_id,
            'teacher_id' => $this->teacher_id,
            'remote_link_id' => $this->remote_link_id,
        ];

        // 受付の種類（カメラ・先生・出席URL）が同じで、そのほかの種類の列は空
        return array_filter($from, static fn (?int $id): bool => $id !== null) === $source;
    }

    // この照合で記録した出席（出席にならなかった照合なら null）
    /** @return HasOne<Attendance, $this> */
    public function attendance(): HasOne
    {
        return $this->hasOne(Attendance::class);
    }

    // 消してよい照合ログ：config/school.php の retention.match_logs_days より古いもの
    //   出席記録の match_log_id は、外部キーの nullOnDelete で空になる（出席記録そのものは残る）
    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', self::clockNow()->subDays(config()->integer('school.retention.match_logs_days', 365)));
    }
}
