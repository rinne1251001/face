<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Face\FaceDataEncrypter;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * 入校証（FeliCa）。student_id が null のカードは、まだ誰のものでもない
 *
 * IDm は平文では保存しない（データベースの中身だけが漏れたときに、入校証を複製されないように）
 *   idm_hash      … 検索用の HMAC（同じ IDm なら同じ値。一意）。鍵は FaceDataEncrypter（FACE_DATA_KEY。空なら APP_KEY）
 *   idm_encrypted … 画面に出すときに戻す、暗号化した値
 *   使う側は、これまでどおり $card->idm で読み書きする（下の idm()）。探すときは where('idm', …) ではなく forIdm() を使う
 *   部分一致の検索・IDm の順の並び替えはできない（検索は16桁すべてを入れる）
 *   鍵を替えたときは faces:reencrypt で、2つの列とも今の鍵で作り直す（それまでは、前の鍵の行も forIdm() で見つかる）
 *
 * @property string|null $idm IDm（大文字の16進数16桁。鍵が違って戻せないときは null）
 * @property string $idm_hash
 * @property string $idm_encrypted
 */
class StudentCard extends Model
{
    // IDm は 8 バイト = 16 桁の 16 進数（バリデーションの regex に使う）
    public const IDM_PATTERN = '/^[0-9A-Fa-f]{16}$/';

    private const HASH_PREFIX = 'student-card-idm|';

    protected $fillable = ['student_id', 'idm', 'is_active'];

    protected $hidden = ['idm_hash', 'idm_encrypted'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    // 持ち主の生徒（まだ決まっていなければ null）
    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    // このカードをタッチした記録
    /** @return HasMany<CardRead, $this> */
    public function reads(): HasMany
    {
        return $this->hasMany(CardRead::class);
    }

    // 本人確認に使えるカードだけ（使用中 かつ 持ち主が決まっている）
    // 使い方：StudentCard::usable()->forIdm($idm)->first()
    /** @param Builder<StudentCard> $query */
    public function scopeUsable(Builder $query): void
    {
        $query->where('is_active', true)->whereNotNull('student_id');
    }

    // この IDm の入校証（大文字・小文字や区切りは問わない）
    /** @param Builder<StudentCard> $query */
    public function scopeForIdm(Builder $query, string $idm): void
    {
        $query->whereIn('idm_hash', self::hashesOf($idm));
    }

    // この IDm の入校証か（暗号化した値は戻さずに、検索用の値で比べる）
    public function hasIdm(string $idm): bool
    {
        return in_array($this->idm_hash, self::hashesOf($idm), true);
    }

    /**
     * この IDm の入校証（なければ、誰のものでもない入校証として登録する）
     *   前の鍵で入れた行も見つけるために、先に探してから作る。同時に2台で読み取っても、一意制約違反なら先に作られた行を読む
     */
    public static function findOrRegister(string $idm): self
    {
        $card = self::query()->forIdm($idm)->first();
        if ($card !== null) {
            return $card;
        }

        try {
            return self::query()->withSavepointIfNeeded(static fn (): self => self::query()->create(['idm' => $idm]));
        } catch (UniqueConstraintViolationException $e) {
            return self::query()->forIdm($idm)->first() ?? throw $e;
        }
    }

    // 検索用の値（今の鍵の HMAC。同じ鍵で作る、ほかの値と重ならないように、何の値かを頭に付ける）
    public static function hashOf(string $idm, FaceDataEncrypter $encrypter): string
    {
        return $encrypter->hmac(self::HASH_PREFIX.self::normalizeIdm($idm));
    }

    /** @return list<string> 今の鍵と、前の鍵の検索用の値 */
    private static function hashesOf(string $idm): array
    {
        return app(FaceDataEncrypter::class)->hmacs(self::HASH_PREFIX.self::normalizeIdm($idm));
    }

    // IDm を「大文字の16進数16桁」にそろえる（リーダーによって小文字・空白・コロン入りで届くことがあるため）
    public static function normalizeIdm(?string $idm): ?string
    {
        $idm = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $idm));

        return $idm === '' ? null : $idm;
    }

    // 読むときは暗号化した値を戻し、保存するときは、そろえた形にして2つの列（検索用の値・暗号化した値）に入れる
    /** @return Attribute<string|null, string> */
    protected function idm(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value, array $attributes): ?string {
                $encrypted = $attributes['idm_encrypted'] ?? null;
                if (! is_string($encrypted)) {
                    return null; // まだ保存していない入校証（新規作成の画面）
                }
                try {
                    return app(FaceDataEncrypter::class)->decryptString($encrypted);
                } catch (DecryptException $e) {
                    report($e); // 鍵が違う。一覧などの画面全体は止めない

                    return null;
                }
            },
            set: function (string $value): array {
                $encrypter = app(FaceDataEncrypter::class);

                return ['idm_hash' => self::hashOf($value, $encrypter), 'idm_encrypted' => $encrypter->encryptString((string) self::normalizeIdm($value))];
            },
        )->shouldCache();
    }
}
