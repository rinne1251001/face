<?php

declare(strict_types=1);

namespace App\Actions\Roster;

/**
 * 年度の終わりに合わせて、年度更新（Admin\AcademicYearController）で日を決めておいた生徒・教師を停止する（1日1回）
 *   ・卒業・退学した生徒を、照合の対象から外す（DeactivateStudents）
 *   ・続けない教師の「ログイン可」を外す（EndTeacherLogins）
 *   決めておいた日になっていなければ、何もしない。何日か遅れて動いても、外した日時は決めておいた日になる
 *
 * 動かすところ
 *   ・cron がある環境 … 毎日 3:00 の roster:year-end（routes/console.php）
 *   ・cron がない環境 … ふつうのリクエストをきっかけにした、1日1回の処理（App\Jobs\PruneExpiredRecords）が、古い記録を消す前に呼ぶ
 */
final readonly class ApplyYearEnd
{
    public function __construct(
        private DeactivateStudents $deactivateStudents,
        private EndTeacherLogins $endTeacherLogins,
    ) {}

    /** @return array{students: int, teachers: int} 停止した生徒と、ログインできなくした教師の人数 */
    public function handle(): array
    {
        return [
            'students' => $this->deactivateStudents->applyDue(),
            'teachers' => $this->endTeacherLogins->applyDue(),
        ];
    }
}
