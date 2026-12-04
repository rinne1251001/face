<?php

declare(strict_types=1);

namespace App\Services\Face;

use Illuminate\Support\Facades\DB;

final class FaceIndexVersion
{
    private const TABLE = 'face_index_state';

    public function current(): int
    {
        return (int) (DB::table(self::TABLE)->where('id', 1)->value('version') ?? 0);
    }

    /** 顔写真の追加・削除、生徒の有効/停止の変更と「同じトランザクション」で呼ぶ */
    public function bump(): void
    {
        $updated = DB::table(self::TABLE)->where('id', 1)->increment('version');

        if ($updated === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'version' => 1]);
        }
    }
}