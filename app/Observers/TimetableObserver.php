<?php

declare(strict_types=1);

namespace App\Observers;

use App\Services\TimetableVersion;
use Illuminate\Database\Eloquent\Model;

// 時間割に関わるモデルを保存・削除したら、時間割の版を上げる
// 次のモデルに #[ObservedBy([TimetableObserver::class])] で付ける
//   Subject（曜日・時限・教室は、授業の保存と一緒に作り直される）／ CalendarDay ／ SpecialClass ／ ClassLessonChange
//   AcademicYear（期間）／ SchoolClass（ホームルームの教室。消すと、クラスの行と授業変更も消える）／ Classroom（消すと、時間割の教室も消える）
// クエリビルダーでまとめて書き換えたとき（Model::query()->update() など）はイベントが出ないので、そこでは TimetableVersion::bump() を直接呼ぶ
final readonly class TimetableObserver
{
    public function __construct(private TimetableVersion $version) {}

    // 作成・更新のどちらでも呼ばれる（何も変わっていない update() でも呼ばれる）
    public function saved(Model $model): void
    {
        $this->version->bump();
    }

    public function deleted(Model $model): void
    {
        $this->version->bump();
    }
}
