<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\MillisecondDateTime;
use App\Enums\TimeSource;
use App\Models\Concerns\ReadsClock;
use App\Services\Checkin\OccurredAt;
use Carbon\CarbonImmutable;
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
 * @property int|null $camera_id 教室のカメラでタッチした（先生の受付の画面・管理者のタッチなら null）
 * @property int|null $recorded_by_teacher_id 先生の受付の画面でタッチした（カメラ・管理者のタッチなら null）
 * @property CarbonImmutable|null $captured_at かざした時刻（回線が切れていて、あとから届いたタッチでも、かざした時刻。管理者のタッチは null）
 * @property TimeSource|null $time_source captured_at が、どの時刻か（端末の時刻・遅れて届いた端末の時刻・届いた時刻）
 * @property \Illuminate\Support\Carbon|null $created_at サーバーに届いた時刻（送り直しでは増えないので、最初のタッチが届いた時刻）
 * @property bool $card_only 入校証のみの受付でのタッチ（このタッチで出席を記録する。入校証＋顔認証・管理者のタッチなら false）
 */
class CardRead extends Model
{
    use MassPrunable;
    use ReadsClock; // clockNow()（prunable() の「いま」。受付と同じ時計）

    public const UPDATED_AT = null; // created_at は、サーバーに届いた時刻（かざした時刻は captured_at）

    protected $fillable = ['student_card_id', 'student_id', 'request_id', 'camera_id', 'recorded_by_teacher_id', 'card_only', 'captured_at', 'time_source'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'student_card_id' => 'integer',
            'student_id' => 'integer',
            'camera_id' => 'integer',
            'recorded_by_teacher_id' => 'integer',
            'card_only' => 'boolean',
            'captured_at' => MillisecondDateTime::class, // ミリ秒まで残す
            'time_source' => TimeSource::class,
        ];
    }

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
    //   同じカードを2台のリーダーで同時にタッチしても、一意制約違反にしない（StudentCard::findOrRegister()）
    // $idm は、先にバリデーションで「16桁の16進数」か確かめておく
    public static function record(string $idm): self
    {
        $card = StudentCard::findOrRegister($idm);

        return $card->reads()->create(['student_id' => $card->student_id]);
    }

    // タッチした教室のカメラ（先生の受付の画面・管理者のタッチなら null）
    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    // 先生の受付の画面でタッチしたときの、その先生（カメラ・管理者のタッチなら null）
    /** @return BelongsTo<Teacher, $this> */
    public function recordedByTeacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'recorded_by_teacher_id');
    }

    /**
     * 受付の画面のタッチを記録する（同じ request_id の行がすでにあれば、新しく作らずにその行を返す）
     *   request_id は受付の画面から必ず送られてくる（ReadsCheckinMeta・Camera\MatchController::card() で必須にしている）
     *   先にあった行が、このタッチの送り直しか（同じ入校証・同じ端末・同じ受付の方法か）は、呼ぶ側が isSameTouch() で確かめる
     *   （ResolveCardTouch。違えば 409）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}  $source  タッチした端末（教室のカメラ、または先生の受付の画面）
     * @param  OccurredAt  $occurred  かざした時刻（あとから届いたタッチでも、いつかざしたかがわかるように残す）
     * @param  bool  $cardOnly  入校証のみの受付か（このタッチで出席を記録する）
     */
    public static function recordTouch(StudentCard $card, int $studentId, string $requestId, array $source, OccurredAt $occurred, bool $cardOnly): self
    {
        return self::query()->createOrFirst(
            ['request_id' => $requestId],
            [
                'student_card_id' => $card->id,
                'student_id' => $studentId,
                'camera_id' => $source['camera_id'] ?? null,
                'recorded_by_teacher_id' => $source['teacher_id'] ?? null,
                'card_only' => $cardOnly,
                'captured_at' => $occurred->at,
                'time_source' => $occurred->source,
            ],
        );
    }

    /**
     * この端末でのタッチか（教室のカメラ、または先生の受付の画面）
     *
     * @param  array{camera_id: int}|array{teacher_id: int}  $source
     */
    public function isFrom(array $source): bool
    {
        return isset($source['camera_id'])
            ? $this->camera_id === $source['camera_id'] && $this->recorded_by_teacher_id === null
            : $this->recorded_by_teacher_id === $source['teacher_id'] && $this->camera_id === null;
    }

    /**
     * 同じタッチ（同じ入校証・同じ端末・同じ受付の方法）か。同じ request_id の送り直しなら、すべて同じになる
     *
     * @param  array{camera_id: int}|array{teacher_id: int}  $source
     */
    public function isSameTouch(int $cardId, array $source, bool $cardOnly): bool
    {
        return $this->student_card_id === $cardId && $this->isFrom($source) && $this->card_only === $cardOnly;
    }

    // 消してよいタッチの記録：retention.card_reads_days より古いもの
    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', self::clockNow()->subDays(config()->integer('school.retention.card_reads_days', 90)));
    }
}
