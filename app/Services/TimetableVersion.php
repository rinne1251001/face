<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

// 時間割の版（timetable_state の1行だけの数）
//   授業・休校や振替（CalendarDay）・変則授業（SpecialClass）・クラスの授業変更（ClassLessonChange）を保存・削除するたびに +1 する
//   （TimetableObserver が、その保存と同じトランザクションの中で呼ぶ。保存が取り消されたら、+1 も取り消される）
//   キャッシュのキーにこの版を入れておけば、時間割が変わったときに、どのサーバーでも古いキャッシュは使われない
//
// 名簿の版（同じ表の、別の行）
//   生徒のクラス替え・受講する授業の変更で +1 する（RosterObserver・SyncStudentSubjects・生徒の一斉追加）
//   時間割の版とは分ける：生徒を1人直すたびに、時間割だけで決まるもの（確定した月の出席の集計など）まで作り直さないように
//   教室ごとの授業（ClassroomLessonCache）・授業ごとの時限とクラス（SubjectLessonCache）・授業ごとの受講生（LessonRoster）は、
//     生徒のクラスや受講でも変わるので、両方の版（withRoster()）をキーに入れる
//   休学・退学の登録では上げない（その日に通っているかは、LessonRoster がその日の休学の記録で決める）
final class TimetableVersion
{
    private const TABLE = 'timetable_state';

    private const TIMETABLE = 1; // 時間割の版の行

    private const ROSTER = 2; // 名簿の版の行（はじめて bumpRoster() したときに作る）

    // 今の時間割の版（行がなければ 0）
    public function current(): int
    {
        return (int) (DB::table(self::TABLE)->where('id', self::TIMETABLE)->value('version') ?? 0);
    }

    // 時間割の版と名簿の版（キャッシュのキーに入れる文字列。SQL は1回）
    public function withRoster(): string
    {
        $versions = DB::table(self::TABLE)->whereIn('id', [self::TIMETABLE, self::ROSTER])->pluck('version', 'id');
        $of = static fn (int $id): string => is_numeric($versions->get($id)) ? (string) $versions->get($id) : '0';

        return $of(self::TIMETABLE).'.'.$of(self::ROSTER);
    }

    // 時間割の版を +1 する（時間割を変える保存と、同じトランザクションの中で呼ぶ）
    public function bump(): void
    {
        $this->increment(self::TIMETABLE);
    }

    // 名簿の版を +1 する（生徒のクラス・受講する授業を変える保存と、同じトランザクションの中で呼ぶ）
    public function bumpRoster(): void
    {
        $this->increment(self::ROSTER);
    }

    private function increment(int $id): void
    {
        // 行がない（はじめて・行を消してしまった）ときは作る
        if (DB::table(self::TABLE)->where('id', $id)->increment('version') === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => $id, 'version' => 1]);
        }
    }
}
