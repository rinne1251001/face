<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedVector;
use App\Models\Concerns\ReadsClock;
use App\Observers\FaceIndexObserver;
use App\Services\Face\FaceImageStore;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([FaceIndexObserver::class])]
class FaceSample extends Model
{
    // 保持期限を過ぎた顔写真を、1日1回消す（config/school.php の retention.prune）
    //   MassPrunable ではなく Prunable：1行ずつ delete() するので、pruning() で画像のファイルも消せて、
    //   FaceIndexObserver も動いて照合の版が上がる
    use Prunable;
    use ReadsClock; // clockNow()（prunable() の「いま」。受付と同じ時計）

    protected $fillable = ['student_id', 'image_path', 'embedding', 'dimension', 'model_version'];

    // 特徴量はJSONレスポンスに含めない
    protected $hidden = ['embedding'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['embedding' => EncryptedVector::class]; // 暗号化して保存する（App\Casts\EncryptedVector）
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * 消してよい顔写真：照合の対象から外して（卒業・退学・停止）から、保持期間が過ぎた生徒のもの
     * 保持期間は config/school.php の retention.face_samples_days_after_leave（students.deactivated_at から数える）
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $days = config()->integer('school.retention.face_samples_days_after_leave', 90);

        return static::query()->whereHas('student', static fn (Builder $student) => $student
            ->where('is_active', false)
            ->where('deactivated_at', '<', self::clockNow()->subDays($days)));
    }

    // 行を消す前に、画像のファイルも消す（暗号化して置いた写真も、暗号化する前の写真も。App\Services\Face\FaceImageStore）
    protected function pruning(): void
    {
        if ($this->image_path !== null) {
            app(FaceImageStore::class)->delete($this->image_path);
        }
    }
}
