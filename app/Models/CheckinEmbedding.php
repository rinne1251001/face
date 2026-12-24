<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedVector;
use App\Models\Concerns\ReadsClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * 受付で送られた特徴量（使い回しの検知だけに使う。App\Services\Face\ReplayGuard）
 *
 * @property int $id
 * @property int $student_id
 * @property int|null $match_log_id
 * @property string $request_id
 * @property list<float>|null $embedding 新しい順に replay.max_compare 件まで。それより古い分は消してある（ReplayGuard::forgetOldEmbeddings()）
 * @property string $fingerprint 正規化した特徴量の HMAC（同じ値の送り直しを、復号せずに索引で見つける）
 * @property string $model_version
 */
class CheckinEmbedding extends Model
{
    use MassPrunable;
    use ReadsClock; // clockNow()（prunable() の「いま」。受付と同じ時計）

    public const UPDATED_AT = null;

    protected $fillable = ['student_id', 'match_log_id', 'request_id', 'embedding', 'fingerprint', 'model_version'];

    protected $hidden = ['embedding', 'fingerprint'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['embedding' => EncryptedVector::class]; // 顔写真の特徴量と同じく暗号化して保存する
    }

    // 消してよい記録：config/face.php の replay.window_days より古いもの（それより古い送信とは比べない）
    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', self::clockNow()->subDays(config()->integer('face.replay.window_days', 30)));
    }
}
