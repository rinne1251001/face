<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\Enrollment;
use App\Services\PastClass;
use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * 在籍（クラス・出席番号・学科・学年）を変える。クラスを替えたら、前のクラスにいた期間を残す（PastClass。残すのは、ここだけ）
 *   過去の日の出欠は、その日のクラスで判定する（前のクラスの担任の表にも、いた間の分は残る）
 *   生徒の画面（Admin\StudentController::update()）が、保存のトランザクションの中で呼ぶ（ここでは始めない）
 *
 * いつから替わるか（$since）
 *   ・日付            … その日から新しいクラス（前の日まで、前のクラス）
 *   ・FROM_START      … 年度の最初から新しいクラスだったことにする（入力の間違いを直すとき。前のクラスの記録は残さない）
 *   ・null（決めていない）… changeDay()（もう出欠を取り始めていれば今日から、まだなら年度の最初から。受講の ChangeTaking と同じ考え方）
 *   クラスを替えずに日付だけを変えたら、前のクラスとの境目を動かす（前のクラスがなければ、何もしない）
 */
final readonly class ChangeClass
{
    public function __construct(private ClockInterface $clock) {}

    /**
     * @param  array<string, mixed>  $attributes  enrollments の列（school_class_id を必ず入れる）
     * @param  string|null  $since  新しいクラスになる日（上の説明を参照）
     */
    public function handle(Enrollment $enrollment, array $attributes, ?string $since = null): void
    {
        // ロックしてから読み直す（同じ生徒の保存が重なっても、前のクラスの期間が重ならないように）
        $before = Enrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
        $enrollment->fill($attributes);
        $this->keepPastClass($before, $enrollment->school_class_id, $since);
        $enrollment->save(); // 名簿の版は、observer が上げる（RosterObserver。境目の日だけを変えて、在籍の列が変わらないときも動く）
    }

    /**
     * 前のクラスと、いまのクラスになった日（生徒の編集画面の初期値）
     *
     * @return array{past: list<array{class_id: int, attend_number: string|null, starts_on: string, ends_on: string}>, since: string} since … 年度の最初からなら FROM_START
     */
    public function historyOf(Enrollment $enrollment): array
    {
        $past = array_values(DB::table(PastClass::TABLE)
            ->where('enrollment_id', $enrollment->id)
            ->orderBy('starts_on')
            ->get()
            ->map(static function (object $row): array {
                [$start, $end] = TakingPeriod::of($row);

                return [
                    'class_id' => is_numeric($row->school_class_id) ? (int) $row->school_class_id : 0,
                    'attend_number' => is_scalar($row->attend_number) ? (string) $row->attend_number : null,
                    'starts_on' => $start,
                    'ends_on' => $end,
                ];
            })
            ->all());
        $last = end($past);

        return ['past' => $past, 'since' => $last === false ? TakingPeriod::FROM_START : self::shift($last['ends_on'], 1)];
    }

    /**
     * 日付を決めないでクラスを替えたとき、いつから替わるか
     *   その生徒が受けた授業（その年度）の出欠を、きのうまでに1件でも取っていれば、今日。まだなら、年度の最初から
     */
    public function changeDay(Enrollment $enrollment): string
    {
        $today = CarbonImmutable::instance($this->clock->now())->toDateString();
        $started = DB::table(TakingPeriod::TABLE)
            ->join('subjects', 'subjects.id', '=', TakingPeriod::TABLE.'.subject_id')
            ->join('academic_years', 'academic_years.id', '=', 'subjects.academic_year_id')
            ->where(TakingPeriod::TABLE.'.student_id', $enrollment->student_id)
            ->where('academic_years.id', $enrollment->academic_year_id)
            ->where('academic_years.start_date', '<', $today)
            ->where('academic_years.end_date', '>=', $today)
            ->whereExists(static fn (Builder $held): Builder => $held->selectRaw('1')->from('attendances')
                ->whereColumn('attendances.subject_id', 'subjects.id')
                ->where('attendances.date', '<', $today))
            ->exists();

        return $started ? $today : TakingPeriod::FROM_START;
    }

    private function keepPastClass(Enrollment $before, ?int $classId, ?string $since): void
    {
        ['past' => $past, 'since' => $currentSince] = $this->historyOf($before);
        $changed = $before->school_class_id !== $classId;
        if (! $changed && ($since === null || $past === [] || $since === $currentSince)) {
            return;
        }

        $since ??= $this->changeDay($before);
        $last = self::shift($since, -1); // 前のクラスの最後の日
        if ($changed && $before->school_class_id !== null) {
            $past[] = ['class_id' => $before->school_class_id, 'attend_number' => $before->attend_number, 'starts_on' => $currentSince, 'ends_on' => $last];
        }

        // 新しいクラスになる日より前の期間だけを残す
        $kept = [];
        foreach ($past as $period) {
            if ($period['starts_on'] < $since) {
                $kept[] = ['ends_on' => min($period['ends_on'], $last)] + $period;
            }
        }
        $previous = array_pop($kept);
        if (! $changed && $previous !== null) {
            $previous['ends_on'] = $last; // 境目の日だけを変えた：前のクラスを、そこまで延ばす
        }
        // すぐ前のクラスが、新しいクラスと同じ（まちがえて替えて、すぐに戻した など）なら、続けていたことにする
        if ($previous !== null && $previous['class_id'] !== $classId) {
            $kept[] = $previous;
        }

        DB::table(PastClass::TABLE)->where('enrollment_id', $before->id)->delete();
        if ($kept !== []) {
            DB::table(PastClass::TABLE)->insert(array_map(static fn (array $period): array => [
                'enrollment_id' => $before->id,
                'school_class_id' => $period['class_id'],
                'attend_number' => $period['attend_number'],
                'starts_on' => $period['starts_on'],
                'ends_on' => $period['ends_on'],
            ], $kept));
        }
    }

    private static function shift(string $day, int $days): string
    {
        return CarbonImmutable::parse($day)->addDays($days)->toDateString();
    }
}
