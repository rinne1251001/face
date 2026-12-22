<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\Student;
use App\Models\StudentCard;
use App\Services\Face\FaceIndexVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * 年度更新で卒業・退学した生徒を、照合の対象から外す（Admin\AcademicYearController）
 *   ・at()       … その場で外す（年度が終わったあとの年度更新）
 *   ・schedule() … 外す日を決めておく（年度が終わる前の年度更新。年度の最終日までは、これまでどおり受付できる）
 *   ・applyDue() … 決めておいた日になった生徒を外す（1日1回。ApplyYearEnd）
 *
 * 外すとき（どちらも同じ）
 *   ・生徒を停止（is_active を false）にして、外した日時（deactivated_at）を入れる
 *     顔写真と特徴量は、この日時から config/school.php の retention.face_samples_days_after_leave 日たつと消える（FaceSample::prunable()）
 *   ・その生徒の入校証も使用停止にする（入校証そのものや、タッチの記録は消さない）
 *   ・もともと外れている生徒の日時は変えない
 *   年度の途中の退学は、退学日に合わせてすぐに外すので、ここではなく Admin\StudentLeaveController でする
 *   update() ではモデルのイベントが出ない（Student::booted()・FaceIndexObserver を通らない）ので、日時と照合の版は、ここで入れる
 */
final readonly class DeactivateStudents
{
    private const CHUNK = 500; // 人数が多くても、1回の SQL が長くなりすぎないように分ける

    public function __construct(
        private FaceIndexVersion $faceVersion,
        private ClockInterface $clock,
    ) {}

    /**
     * その場で外す（呼ぶ側のトランザクションの中で呼ぶ）
     *
     * @param  list<int>  $studentIds
     * @param  CarbonImmutable  $at  外した日時（deactivated_at）
     */
    public function at(array $studentIds, CarbonImmutable $at): void
    {
        if ($studentIds === []) {
            return;
        }

        foreach (array_chunk($studentIds, self::CHUNK) as $chunk) {
            Student::query()->whereKey($chunk)->where('is_active', true)->update([
                'is_active' => false,
                'deactivated_at' => $at,
                'deactivates_on' => null,
            ]);
            StudentCard::query()->whereIn('student_id', $chunk)->update(['is_active' => false]);
        }
        $this->faceVersion->bump();
    }

    /**
     * 外す日を決めておく。その日になるまでは、生徒も入校証も、これまでどおり使える（呼ぶ側のトランザクションの中で呼ぶ）
     *   もともと外れている生徒は、そのまま（あとで管理者が対象に戻しても、この日には外さない）
     *
     * @param  list<int>  $studentIds
     * @param  CarbonImmutable  $date  外す日（この日の 0 時から対象外）
     */
    public function schedule(array $studentIds, CarbonImmutable $date): void
    {
        foreach (array_chunk($studentIds, self::CHUNK) as $chunk) {
            Student::query()->whereKey($chunk)->where('is_active', true)->update(['deactivates_on' => $date->toDateString()]);
        }
    }

    /**
     * 決めておいた日になった生徒を外す
     *   動かすのが何日か遅れても、外した日時は決めておいた日の 0 時にする（顔写真を残す日数が延びないように）
     *
     * @return int 外した人数
     */
    public function applyDue(): int
    {
        $today = CarbonImmutable::instance($this->clock->now())->toDateString();

        return DB::transaction(function () use ($today): int {
            $due = Student::query()
                ->where('is_active', true)
                ->whereNotNull('deactivates_on')
                ->where('deactivates_on', '<=', $today)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'deactivates_on']);

            foreach ($due->groupBy(static fn (Student $student): string => (string) $student->deactivates_on?->toDateString()) as $date => $students) {
                $this->at(
                    array_values($students->map(static fn (Student $student): int => $student->id)->all()),
                    CarbonImmutable::parse((string) $date, config()->string('app.timezone'))->startOfDay(),
                );
            }

            return $due->count();
        });
    }
}
