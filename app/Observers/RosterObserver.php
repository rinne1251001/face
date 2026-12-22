<?php

declare(strict_types=1);

namespace App\Observers;

use App\Services\TimetableVersion;
use Illuminate\Database\Eloquent\Model;

// 生徒のクラスや受講に関わるモデルを保存・削除したら、名簿の版を上げる（TimetableVersion::bumpRoster()）
// 次のモデルに #[ObservedBy([RosterObserver::class])] で付ける
//   Student（消すと、在籍と受講も消える）／ Enrollment（クラス替え）
// まとめて INSERT したとき（生徒の一斉追加）と、受講する授業を入れ替えたとき（SyncStudentSubjects）はイベントが出ないので、
// そこでは TimetableVersion::bumpRoster() を直接呼ぶ
final readonly class RosterObserver
{
    public function __construct(private TimetableVersion $version) {}

    public function saved(Model $model): void
    {
        $this->version->bumpRoster();
    }

    public function deleted(Model $model): void
    {
        $this->version->bumpRoster();
    }
}
