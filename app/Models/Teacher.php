<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RotatesRememberToken;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class Teacher extends Authenticatable
{
    use RotatesRememberToken; // パスワードを変えたら remember_token を作り直す

    protected $fillable = ['login_id', 'password', 'name', 'can_login'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'can_login' => 'boolean'];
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
