<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 入校証をタッチした記録
 *
 * @property int $id
 * @property int $student_card_id
 * @property int|null $student_id
 * @property string|null $request_id 端末が送る冪等キー（同じタッチの再送で行を増やさない。管理者のタッチは null）
 */
class CardRead extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null; // タッチした時刻（created_at）だけ使う

    protected $fillable = ['student_card_id', 'student_id', 'request_id'];

    // タッチしたカード
    /** @return BelongsTo<StudentCard, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(StudentCard::class, 'student_card_id');
    }

    // タッチした時点でカードを持っていた生徒
    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    // タッチされた IDm を記録する（はじめてのカードなら、誰のものでもないカードとして登録する。管理者の「入校証の照合・登録」）
    //   同じカードを2台のリーダーで同時にタッチしても、一意制約違反にしない（createOrFirst：作れなければ、先に作られた行を読む）
    // $idm は、先にバリデーションで「16桁の16進数」か確かめておく
    public static function record(string $idm): self
    {
        $card = StudentCard::query()->createOrFirst(['idm' => StudentCard::normalizeIdm($idm)]);

        return $card->reads()->create(['student_id' => $card->student_id]);
    }

    // 受付の画面のタッチを記録する（同じ request_id の再送なら、先に記録した行を返す）
    public static function recordTouch(StudentCard $card, int $studentId, ?string $requestId): self
    {
        if ($requestId === null) {
            return $card->reads()->create(['student_id' => $studentId]);
        }

        return self::query()->createOrFirst(
            ['request_id' => $requestId],
            ['student_card_id' => $card->id, 'student_id' => $studentId],
        );
    }

    // 消してよいタッチの記録：retention.card_reads_days より古いもの
    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(config()->integer('school.retention.card_reads_days', 90)));
    }
}