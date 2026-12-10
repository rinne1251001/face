<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RotatesRememberToken;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

// 教室に置きっぱなしにするカメラ（パソコン）
// 管理者・教師と同じようにログインする（教室を選んでパスワードを入れる）。ログインしたまま照合に使う
class Camera extends Authenticatable
{
    use RotatesRememberToken; // パスワードを変えたら remember_token を作り直す

    protected $fillable = ['classroom_id', 'login_id', 'password', 'can_login'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'classroom_id' => 'integer',
            'password' => 'hashed', // 保存するときに自動でハッシュ化する
            'can_login' => 'boolean', // ログインできるか（false ならログインできない）
        ];
    }

    // 置いてある教室
    /** @return BelongsTo<Classroom, $this> */
    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }
}