<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RotatesRememberToken;
use Illuminate\Foundation\Auth\User as Authenticatable;

// システム管理者
class Admin extends Authenticatable
{
    use RotatesRememberToken; // パスワードを変えたら remember_token を作り直す

    protected $fillable = ['login_id', 'password'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
