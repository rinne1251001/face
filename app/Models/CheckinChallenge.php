<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\MillisecondDateTime;
use App\Models\Concerns\ReadsClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * 受付ごとにサーバーが発行する使い捨ての値と、求める動作（App\Services\Checkin\ChallengeIssuer）
 *
 * @property int $id
 * @property string $nonce
 * @property string $action
 * @property int|null $camera_id
 * @property int|null $teacher_id
 * @property int|null $remote_link_id 出席URLで発行した値（その出席URLでしか使えない）
 * @property string|null $login_key 発行したログインの目印（ChallengeIssuer::loginKey()。まだ使われていない値を、ログインごとに数える・失効させる）
 * @property string|null $batch_id どの補充で発行したか（端末が作る冪等キー。出席URLの分は null）
 * @property CarbonImmutable $issued_at
 * @property CarbonImmutable $expires_at
 * @property string|null $request_id 使った受付（null ならまだ使っていない）
 * @property CarbonImmutable|null $used_at
 */
class CheckinChallenge extends Model
{
    use MassPrunable;
    use ReadsClock; // clockNow()（prunable() の「いま」。受付と同じ時計）

    public $timestamps = false;

    protected $fillable = ['nonce', 'action', 'camera_id', 'teacher_id', 'remote_link_id', 'login_key', 'batch_id', 'issued_at', 'expires_at', 'request_id', 'used_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'camera_id' => 'integer',
            'teacher_id' => 'integer',
            'remote_link_id' => 'integer',
            'issued_at' => MillisecondDateTime::class, // ミリ秒まで残す
            'expires_at' => MillisecondDateTime::class,
            'used_at' => MillisecondDateTime::class,
        ];
    }

    // 消してよい値：期限が切れてから retention_days 日たったもの
    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', self::clockNow()->subDays(config()->integer('school.checkin.challenge.retention_days', 7)));
    }
}
