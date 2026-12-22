<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\Teacher;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

/**
 * ログイン中の教師（教師の画面のコントローラーで共通）
 *   ルートの auth:teacher で確かめ済みなので、ふつうは必ず Teacher が返る
 *   $request->user('teacher') の戻り値は Authenticatable|null なので、ここで Teacher に絞る
 *   （@var で型を書くだけだと、確かめずに信じることになる。ログインしていなければ、ログイン画面へ戻す）
 */
trait CurrentTeacher
{
    protected function currentTeacher(Request $request): Teacher
    {
        $teacher = $request->user('teacher');
        if (! $teacher instanceof Teacher) {
            throw new AuthenticationException('ログインしてください。', ['teacher']);
        }

        return $teacher;
    }
}
