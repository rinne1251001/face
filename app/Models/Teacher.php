<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ReadsClock;
use App\Models\Concerns\RotatesRememberToken;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class Teacher extends Authenticatable
{
    use ReadsClock; // clockNow()（ログインできなくなる日になったか。受付と同じ時計）
    use RotatesRememberToken; // パスワードを変えたら remember_token を作り直す

    // login_ends_on は入れない（年度更新で決める。EndTeacherLogins。画面からは受け取らない）
    protected $fillable = ['login_id', 'password', 'name', 'can_login'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'can_login' => 'boolean', 'login_ends_on' => 'immutable_date'];
    }

    // 管理者が「ログイン可」を手で変えたら、決めておいた「ログインできなくなる日」は取り消す（手で変えた内容を、あとから自動で変えないように）
    protected static function booted(): void
    {
        static::saving(static function (Teacher $teacher): void {
            if ($teacher->isDirty('can_login')) {
                $teacher->login_ends_on = null;
            }
        });
    }

    // いまログインできるか（ログイン・ログイン中の操作・教室のカメラの画面のパスワード確認の、どれもこれで決める）
    //   「ログイン可」で、ログインできなくなる日（login_ends_on）の 0 時になっていないこと
    public function canLogin(): bool
    {
        return $this->can_login && ($this->login_ends_on === null || self::clockNow()->lt($this->login_ends_on));
    }

    // いつまでログインできるか（年度が終わる前に年度更新をした、続けない教師。年度の最終日。決まっていない・もうログインできないなら null）
    public function loginUntil(): ?CarbonImmutable
    {
        return $this->can_login ? $this->login_ends_on?->subDay() : null;
    }

    // 受け持ちクラス（0個以上）
    /** @return BelongsToMany<SchoolClass, $this> */
    public function schoolClasses(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class);
    }

    // 担当授業（0個以上）
    /** @return BelongsToMany<Subject, $this> */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class);
    }

    // この教師の名前が残っている記録があるか（あれば削除しない。だれが記録・変更したかが、わからなくなるため）
    //   出欠の手動の登録・先生の受付での記録、出欠の変更の記録、照合ログ、入校証のタッチ、発行した出席URL
    //   データベースでも、これらの表の外部キーを restrictOnDelete にしてあるので、画面を通らない削除も断られる
    public function hasRecords(): bool
    {
        return Attendance::query()->where('teacher_id', $this->id)->exists()
            || Attendance::query()->where('recorded_by_teacher_id', $this->id)->exists()
            || AttendanceChange::query()->where('teacher_id', $this->id)->exists()
            || MatchLog::query()->where('teacher_id', $this->id)->exists()
            || CardRead::query()->where('recorded_by_teacher_id', $this->id)->exists()
            || RemoteLink::query()->where('teacher_id', $this->id)->exists();
    }

    // この授業を担当しているか（担当外の授業の出席を見たり変えたりできないようにする）
    public function teachesSubject(Subject $subject): bool
    {
        return $this->subjects()->whereKey($subject->id)->exists();
    }

    // このクラスを受け持っているか
    public function hasSchoolClass(SchoolClass $schoolClass): bool
    {
        return $this->schoolClasses()->whereKey($schoolClass->id)->exists();
    }
}
