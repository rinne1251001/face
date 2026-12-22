<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CheckinMode;
use App\Models\Concerns\ReadsClock;
use App\Models\Concerns\RotatesRememberToken;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

// 教室に置きっぱなしにするカメラ（パソコン）
// 管理者・教師と同じようにログインする（教室を選んでパスワードを入れる）。ログインしたまま照合に使う
//
// 受付の状態（受付の方法・一時停止）は、この行に置く（以前はセッションに入れていた）
//   セッションはリクエストの最後にまるごと書き戻されるので、同時に動いていた照合・授業の一覧の読み直しが、
//   切り替える前の状態で上書きしてしまうことがあった（「入校証のみ」から戻したのに、黙って「入校証のみ」に戻る）。
//   変えるときは updateCheckinState() で、変える列だけを UPDATE する（ほかのリクエストは書き戻さない）
//   読むときは、リクエストごとにログインの確認で読み込んだこの行の値を使う
/**
 * @property int $id
 * @property int $classroom_id
 * @property string $login_id
 * @property bool $can_login
 * @property CheckinMode $checkin_mode 受付の方法（ふだんは card_face）
 * @property CarbonImmutable|null $paused_at 受付を一時停止した日時（受付中なら null）
 */
class Camera extends Authenticatable
{
    use ReadsClock; // clockNow()（一時停止した時刻。受付と同じ時計）
    use RotatesRememberToken; // パスワードを変えたら remember_token を作り直す

    // 受付の状態（checkin_mode・paused_at）は入れない（updateCheckinState() でだけ変える）
    protected $fillable = ['classroom_id', 'login_id', 'password', 'can_login'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = [
        'checkin_mode' => 'card_face', // DB の既定値と同じ（作ったばかりの行でも、読み直さずに使えるように）
    ];

    protected function casts(): array
    {
        return [
            'classroom_id' => 'integer',
            'password' => 'hashed', // 保存するときに自動でハッシュ化する
            'can_login' => 'boolean', // ログインできるか（false ならログインできない）
            'checkin_mode' => CheckinMode::class,
            'paused_at' => 'immutable_datetime',
        ];
    }

    // 置いてある教室
    /** @return BelongsTo<Classroom, $this> */
    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    // このカメラで受け付けた記録があるか（あれば削除しない。どのカメラで記録したかが、わからなくなるため）
    //   出席の記録・照合ログ・入校証のタッチ。データベースでも、外部キーを restrictOnDelete にしてある
    public function hasRecords(): bool
    {
        return Attendance::query()->where('camera_id', $this->id)->exists()
            || MatchLog::query()->where('camera_id', $this->id)->exists()
            || CardRead::query()->where('camera_id', $this->id)->exists();
    }

    // 受付の方法
    public function checkinMode(): CheckinMode
    {
        return $this->checkin_mode;
    }

    // 受付を一時停止しているか
    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    // 画面に渡す受付の状態（camera.match の data-mode・data-paused と、授業の一覧・mode の返事）
    /** @return array{mode: string, paused: bool} */
    public function checkinState(): array
    {
        return [
            'mode' => $this->checkinMode()->value,
            'paused' => $this->isPaused(),
        ];
    }

    /**
     * 受付の状態を変える（null の項目は変えない）
     *   変える列だけを UPDATE する。save() は使わない（save() は読み込んだときの値と比べて変わった列だけを書くので、
     *   その間にほかのリクエストが変えていると、変えたい値が「変わっていない」とみなされて書かれないことがある）
     */
    public function updateCheckinState(?CheckinMode $mode = null, ?bool $paused = null): void
    {
        $values = [];
        if ($mode !== null) {
            $values['checkin_mode'] = $mode->value;
        }
        if ($paused !== null) {
            $values['paused_at'] = $paused ? self::clockNow() : null;
        }
        if ($values === []) {
            return;
        }

        static::query()->whereKey($this->getKey())->update($values);

        // この行の値も合わせる（このリクエストの残りで使う）。保存済みの値として扱い、あとの save() で書き直さない
        $this->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }

    // ふだんの受付（入校証＋顔認証・受付中）に戻す（ログイン・ログアウトのとき。以前のセッションのときと同じ動き）
    public function resetCheckinState(): void
    {
        $this->updateCheckinState(CheckinMode::CardFace, false);
    }
}
