<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

// 時間割の版（timetable_state の1行だけの数）
//   授業・休校や振替（CalendarDay）・変則授業（SpecialClass）・クラスの授業変更（ClassLessonChange）を保存・削除するたびに +1 する
//   （TimetableObserver が、その保存と同じトランザクションの中で呼ぶ。保存が取り消されたら、+1 も取り消される）
//   キャッシュのキーにこの版を入れておけば、時間割が変わったときに、どのサーバーでも古いキャッシュは使われない
//   （ClassroomLessonCache が使う。版を上げない変更 ― 生徒のクラス替え・教室の削除など ― は、キャッシュの有効期限で追いつく）
final class TimetableVersion
{
    private const TABLE = 'timetable_state';

    // 今の版（行がなければ 0）
    public function current(): int
    {
        return (int) (DB::table(self::TABLE)->where('id', 1)->value('version') ?? 0);
    }

    // 版を +1 する（時間割を変える保存と、同じトランザクションの中で呼ぶ）
    public function bump(): void
    {
        $updated = DB::table(self::TABLE)->where('id', 1)->increment('version');

        // 行がない（マイグレーションの初めの1行を消してしまった など）ときは作り直す
        if ($updated === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'version' => 1]);
        }
    }
}
