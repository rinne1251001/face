<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\CheckinWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 出席URL（授業の1コマ＝授業・日付・時限 に1本。生徒が自分の端末で出席を記録するための共通の URL）
 *   URL は /remote/{token}（url()）。先生が発行・編集する（Teacher\RemoteLinkController）
 *   生徒は、学籍番号とキーワードを入れてから、顔認証で記録する（RemoteCheckinController）
 *   受付時間（opens_at 〜 closes_at）は、教室のカメラの受付時間とは別に、先生が決める。受付時間の中は出席（window()）
 *
 * @property int $id
 * @property string $token URL に入れる乱数（作るときに newToken() で入る）
 * @property int $subject_id
 * @property string $date 'Y-m-d' の文字列のまま扱う（attendances.date と同じ）
 * @property int $period
 * @property string $opens_at 受付の始まり（'09:00' の形。DB には秒も入る）
 * @property string $closes_at 受付の終わり（この分まで受け付ける）
 * @property string $keyword 生徒が入れるキーワード（先生が決める）
 * @property int|null $teacher_id 発行した（最後に変えた）先生
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RemoteLink extends Model
{
    public const TOKEN_LENGTH = 40;

    // キーワードの長さの上限（remote_links.keyword の長さ）
    public const KEYWORD_MAX = 50;

    protected $fillable = ['subject_id', 'date', 'period', 'opens_at', 'closes_at', 'keyword', 'teacher_id'];

    // URL の乱数とキーワードは、JSON に出さない（画面に出すときは、先生の画面で直接書く）
    protected $hidden = ['token', 'keyword'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'period' => 'integer',
            'teacher_id' => 'integer',
        ];
    }

    // 作るときに、URL の乱数を入れる（一意制約があるので、万一重なっても二重には作られない）
    protected static function booted(): void
    {
        static::creating(static function (RemoteLink $link): void {
            if (($link->getAttribute('token') ?? '') === '') {
                $link->setAttribute('token', self::newToken());
            }
        });
    }

    // 推測されない乱数（英数字 40 文字。Str::random は random_bytes から作る）
    public static function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    /**
     * キーワードを比べる形にそろえる
     *   全角の英数字・記号・空白は半角に、半角カナは全角に（mb_convert_kana の a・s・K・V）。前後の空白を除き、英字は小文字にする
     *   （スマホの入力で、先頭が大文字になったり、全角で入ったりしても通るように）
     */
    public static function normalizeKeyword(string $keyword): string
    {
        return mb_strtolower(trim(mb_convert_kana($keyword, 'asKV')));
    }

    // 生徒が入れたキーワードが合っているか（比べる時間で、どこまで合っていたかがわからないように hash_equals で比べる）
    public function keywordMatches(string $input): bool
    {
        return hash_equals(self::normalizeKeyword($this->keyword), self::normalizeKeyword($input));
    }

    // 生徒に知らせる URL（例：http://127.0.0.1:8000/remote/{token}）
    //   ホスト名は .env の APP_URL（config('app.url')）から作る。先生がいま開いているホスト名は使わない
    //   （先生が校内の IP アドレスなどで開いていると、家からは届かない URL を配ってしまうため）
    public function url(): string
    {
        return rtrim(config()->string('app.url'), '/').route('remote.show', ['remoteLink' => $this->token], false);
    }

    // このコマ（授業・日付・時限）の出席URLか
    public function isForLesson(int $subjectId, string $date, int $period): bool
    {
        return $this->subject_id === $subjectId && $this->date === $date && $this->period === $period;
    }

    // 受付時間（その日の opens_at 〜 closes_at。時刻は分で比べる。受付時間の中は、いつでも出席。CheckinWindow::between()）
    public function window(): CheckinWindow
    {
        $timezone = config()->string('app.timezone');

        return CheckinWindow::between(
            CarbonImmutable::parse("{$this->date} {$this->opens_at}", $timezone),
            CarbonImmutable::parse("{$this->date} {$this->closes_at}", $timezone),
        );
    }

    // 画面表示用：「12/16（水）1限」
    public function lessonLabel(): string
    {
        $date = CarbonImmutable::parse($this->date);

        return $date->format('n/j').'（'.(Subject::DAYS[$date->dayOfWeekIso] ?? '').'）'.$this->period.'限';
    }

    // 画面表示用：「9:00〜9:10」
    public function timeLabel(): string
    {
        return self::shortTime($this->opens_at).'〜'.self::shortTime($this->closes_at);
    }

    // '09:05' → '9:05'
    private static function shortTime(string $time): string
    {
        return (int) substr($time, 0, 2).substr($time, 2);
    }

    // 時刻は 'H:i' で扱う（DB の time 型は '09:00:00' で返すので、秒を落とす。入れるときは秒を付ける）
    /** @return Attribute<string, string> */
    protected function opensAt(): Attribute
    {
        return self::timeOfDay();
    }

    /** @return Attribute<string, string> */
    protected function closesAt(): Attribute
    {
        return self::timeOfDay();
    }

    /** @return Attribute<string, string> */
    private static function timeOfDay(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): string => is_string($value) ? substr($value, 0, 5) : '',
            set: static fn (string $value): string => strlen($value) === 5 ? "{$value}:00" : $value,
        );
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    // 発行した（最後に変えた）先生
    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    // この出席URLで記録した出席
    /** @return HasMany<Attendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }
}
