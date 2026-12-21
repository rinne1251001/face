<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ReadsClock;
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
 * @property string|null $fingerprint 送られた特徴量の HMAC（同じ request_id の再送が、最初の送信と同じ中身かを確かめる。MatchFace）
 * @property string|null $challenge_nonce その受付で使った使い捨ての値（再送の確認に使う。使わない設定なら null）
 * @property \Illuminate\Support\Carbon|null $created_at 照合した（最初の送信が届いた）時刻
 */
class MatchLog extends Model
{
    use MassPrunable;
    use ReadsClock; // clockNow()（prunable() の「いま」。受付と同じ時計）

    public const UPDATED_AT = null;

    protected $fillable = ['student_id', 'second_student_id', 'similarity', 'margin', 'real_score', 'live_score', 'spoof', 'replay', 'accepted', 'model_version', 'teacher_id', 'camera_id', 'request_id', 'fingerprint', 'challenge_nonce'];

    // 特徴量の指紋は、画面や JSON に出さない（再送の確認にだけ使う）
    protected $hidden = ['fingerprint'];

    protected function casts(): array
    {
        return [
            'student_id' => 'integer',
            'second_student_id' => 'integer',
            'teacher_id' => 'integer',
            'camera_id' => 'integer',
            'accepted' => 'boolean',
            'real_score' => 'float',
            'live_score' => 'float',
            'spoof' => 'boolean',
            'replay' => 'boolean',
        ];
    }

    // 保存するたびに、1位と2位の組み合わせ（pair_key）を入れ直す（どの画面から作っても入るように）
    protected static function booted(): void
    {
        static::saving(static function (MatchLog $log): void {
            $first = $log->getAttribute('student_id');
            $second = $log->getAttribute('second_student_id');
            $log->pair_key = self::pairKeyOf($first === null ? null : (int) $first, $second === null ? null : (int) $second);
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

    // 画面表示用：だれの照合か（「山田先生」「301教室」「照合テスト」）
    public function sourceLabel(): string
    {
        return match (true) {
            $this->teacher !== null => "{$this->teacher->name}先生",
            $this->camera !== null => ($this->camera->classroom->name ?? '教室'),
            default => '照合テスト',
        };
    }

    /**
     * この端末の受付での照合か（教室のカメラ、または先生の受付の画面。管理者の照合テストはどちらでもない）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}  $source
     */
    public function isFrom(array $source): bool
    {
        return isset($source['camera_id'])
            ? $this->camera_id === $source['camera_id'] && $this->teacher_id === null
            : $this->teacher_id === $source['teacher_id'] && $this->camera_id === null;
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