<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * 年度更新の「教師コピー」でチェックを外した教師を、ログインできない設定にする（Admin\AcademicYearController）
 *   ・immediately() … その場でログインできなくする（年度が終わったあとの年度更新）
 *   ・schedule()    … ログインできなくなる日を決めておく（年度が終わる前の年度更新。年度の最終日までは、これまでどおりログインできる）
 *   ・applyDue()    … 決めておいた日になった教師の「ログイン可」を外す（1日1回。ApplyYearEnd）
 *
 * 決めておいた日の 0 時からは、applyDue() が動く前でもログインできない（Teacher::canLogin()。ログイン中の教師も、次の操作でログアウトになる）
 *   applyDue() は、画面の「ログイン可」と、担任の候補などの絞り込み（can_login）を、それに合わせるだけ
 * 教師の行や、過去の受け持ち・担当の記録は消さない（教師の画面の「ログイン可」で、いつでも戻せる）
 * どれも、変えた人数を返す（もともとログインできない教師は数えない）
 */
final readonly class EndTeacherLogins
{
    public function __construct(private ClockInterface $clock) {}

    /** @param  list<int>  $teacherIds */
    public function immediately(array $teacherIds): int
    {
        return $this->active($teacherIds)->update(['can_login' => false, 'login_ends_on' => null]);
    }

    /**
     * @param  list<int>  $teacherIds
     * @param  CarbonImmutable  $date  ログインできなくなる日（この日の 0 時から）
     */
    public function schedule(array $teacherIds, CarbonImmutable $date): int
    {
        return $this->active($teacherIds)->update(['login_ends_on' => $date->toDateString()]);
    }

    public function applyDue(): int
    {
        return Teacher::query()
            ->where('can_login', true)
            ->whereNotNull('login_ends_on')
            ->where('login_ends_on', '<=', CarbonImmutable::instance($this->clock->now())->toDateString())
            ->update(['can_login' => false, 'login_ends_on' => null]);
    }

    /**
     * @param  list<int>  $teacherIds
     * @return Builder<Teacher>
     */
    private function active(array $teacherIds): Builder
    {
        return Teacher::query()->whereKey($teacherIds)->where('can_login', true);
    }
}
