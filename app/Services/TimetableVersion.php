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

    /** @var array<int, string>|null 行の ID => 版（このリクエストで読んだもの。versions()） */
    private ?array $versions = null;

    // 今の時間割の版（行がなければ 0）
    public function current(): int
    {
        return (int) ($this->versions()[self::TIMETABLE] ?? 0);
    }

    // 時間割の版と名簿の版（キャッシュのキーに入れる文字列）
    public function withRoster(): string
    {
        $versions = $this->versions();

        return ($versions[self::TIMETABLE] ?? '0').'.'.($versions[self::ROSTER] ?? '0');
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

    /**
     * 2つの版（SQL は、1回のリクエストで1回。受付1回で、時限・クラス・受講生のキャッシュのキーに5回ほど使うため）
     *   このクラスは、リクエストごとに1つだけ作られる（AppServiceProvider の scoped）
     *   覚えたあとで、ほかのリクエストが版を上げても、このリクエストは前の版のキーを使い続けるだけで、
     *   次のリクエストからは新しい版になる（古い版のキーは、もう読まれない）
     *   トランザクションの中では覚えない：取り消されると、なかったことになった版のキーで、キャッシュを作ってしまうため
     *
     * @return array<int, string>
     */
    private function versions(): array
    {
        if ($this->versions !== null) {
            return $this->versions;
        }

        $versions = [];
        foreach (DB::table(self::TABLE)->whereIn('id', [self::TIMETABLE, self::ROSTER])->get(['id', 'version']) as $row) {
            if (is_numeric($row->id) && is_numeric($row->version)) {
                $versions[(int) $row->id] = (string) $row->version;
            }
        }
        if (DB::transactionLevel() === 0) {
            $this->versions = $versions;
        }

        return $versions;
    }

    private function increment(int $id): void
    {
        $this->versions = null; // 次からは読み直す
        // 行がない（はじめて・行を消してしまった）ときは作る
        if (DB::table(self::TABLE)->where('id', $id)->increment('version') === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => $id, 'version' => 1]);
        }
    }
}
