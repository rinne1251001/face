<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/**
 * パスワードを変えたら、「ログイン状態を保持」のトークン（remember_token）を作り直す（Teacher・Camera・Admin）
 *   ほかの端末に残っている「ログイン状態を保持」のクッキーは、次のアクセスから使えなくなる。
 *   ほかの端末のセッションは、ルートの auth.session（AuthenticateSession。パスワードのハッシュを見比べる）でログアウトになる
 *   自分で変えたときに、いまの端末のクッキーを出し直すのは、呼ぶ側（Teacher\SettingController）
 */
trait RotatesRememberToken
{
    protected static function bootRotatesRememberToken(): void
    {
        static::updating(static function (self $model): void {
            if ($model->isDirty('password')) {
                $model->setRememberToken(Str::random(60));
            }
        });
    }
}
