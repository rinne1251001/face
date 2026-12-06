<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

// 顔の照合ログ（照合するたびに1行。created_at だけ使う）
class MatchLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['student_id', 'second_student_id', 'similarity', 'margin', 'real_score', 'live_score', 'spoof', 'accepted', 'model_version', 'teacher_id', 'camera_id', 'request_id'];

    protected function casts(): array
    {
        return ['accepted' => 'boolean', 'real_score' => 'float', 'live_score' => 'float', 'spoof' => 'boolean'];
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

    // 画面表示用：だれの照合か（「山田先生の受付」「301教室のカメラ」「照合テスト」）
    public function sourceLabel(): string
    {
        return match (true) {
            $this->teacher !== null => "{$this->teacher->name}先生の受付",
            $this->camera !== null => ($this->camera->classroom->name ?? '教室').'のカメラ',
            default => '照合テスト',
        };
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
        return static::query()->where('created_at', '<', now()->subDays(config()->integer('school.retention.match_logs_days', 365)));
    }
}