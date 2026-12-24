<?php

namespace Database\Seeders;

use App\Enums\EnrollmentResult;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\Subject;
use App\Services\AttendanceMonthStats;
use App\Services\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// テスト用の、過去の年度と、今年度の初めからの出席記録（生徒の分析の「推移が似ている卒業生・退学生」の確認用）
//   TestAttendanceSeeder が作るのは今年度の数週間分だけなので、それより前の分を足す
// 実行：php artisan db:seed --class=TestPastAttendanceSeeder（TestDataSeeder のあとで実行する）
//
//   ・もうある記録は消さない・変えない。年度ごとに、いちばん古い記録より前の日だけに足す（2回目の実行では、ほとんど何も増えない）
//   ・件数を減らすため、毎月 DAYS 日までの授業だけに作る（ほかの日は「行われていない授業」になる）
//   ・出席・遅刻は入校証の打刻（1日の最初の授業は、開始の30分前〜）、公欠は教師の手動の記録にする（照合ログは作らない）。欠席は記録なし（アプリでは欠席に数える）
//   ・生徒ごとに、1年のあいだの休み方のタイプ（TYPES）を決める。退学した生徒は「だんだん来なくなる」が多い
class TestPastAttendanceSeeder extends Seeder
{
    private const DAYS = 14;

    // タイプ => [割合（%）, 退学した生徒での割合（%）, 年度の初めの休む確率（%）, 年度の終わりの休む確率（%）, 遅刻する確率（%）]
    private const TYPES = [
        'steady' => [55, 5, 1, 2, 2],
        'average' => [25, 10, 5, 8, 8],
        'slipping' => [10, 60, 4, 55, 12],   // だんだん来なくなる
        'recovering' => [5, 5, 30, 5, 10],   // だんだん来るようになる
        'poor' => [5, 20, 28, 35, 15],
    ];

    private const EXCUSED = 1;        // 公欠になる確率（%）

    private const EXCUSED_FINAL = 8;  // 最終学年の、6月〜10月（就職活動）

    public function run(SchoolCalendar $calendar, AttendanceMonthStats $monthStats): void
    {
        fake()->seed(20260915);
        $total = 0;
        foreach (AcademicYear::query()->where('start_date', '<', today())->orderBy('year')->get() as $year) {
            $total += $this->seedYear($year, $calendar, $monthStats);
        }
        $this->command?->info("過去の年度と、今年度の初めからの出席記録：{$total}件");

        // 終わった年度の推移を数えておく（ふだんは夜に数える。すぐに画面で確かめられるように）
        Artisan::call('attendance:past-trends', ['--fresh' => true]);
    }

    private function seedYear(AcademicYear $year, SchoolCalendar $calendar, AttendanceMonthStats $monthStats): int
    {
        $subjects = Subject::query()->where('academic_year_id', $year->id)->with(['schedules', 'teachers', 'students'])->orderBy('id')->get();
        $from = CarbonImmutable::parse($year->start_date);
        $oldest = Attendance::query()->whereIn('subject_id', $subjects->modelKeys())->min('date'); // この日より前に足す
        $to = CarbonImmutable::parse($year->end_date)->min(CarbonImmutable::parse($oldest ?? today())->subDay());
        if ($to->lt($from)) {
            return 0;
        }
        $calendar->preload($from, $to);
        $profiles = $this->profiles($year);

        $count = 0;
        $months = [];
        DB::transaction(function () use ($subjects, $from, $to, $profiles, &$count, &$months): void {
            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                if ($day->day > self::DAYS) {
                    continue;
                }
                $rows = $this->day($subjects, $day, $profiles, $from->diffInDays($day) / 365);
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('attendances')->insert($chunk);
                }
                $count += count($rows);
                $months[$day->format('Y-m')] = $day;
            }
        });
        foreach ($months as $day) {
            $monthStats->touch(array_map(intval(...), $subjects->modelKeys()), $day); // 終わった月の集計を、数え直させる
        }

        return $count;
    }

    /** @return array<int, array{type: string, final: bool, class_id: int|null}> 生徒ID => タイプなど */
    private function profiles(AcademicYear $year): array
    {
        $profiles = [];
        foreach (Enrollment::query()->where('academic_year_id', $year->id)->with('department')->orderBy('student_id')->get() as $enrollment) {
            $roll = fake()->numberBetween(1, 100);
            $type = 'steady';
            foreach (self::TYPES as $name => $shares) {
                $share = $shares[$enrollment->result === EnrollmentResult::Withdrawn ? 1 : 0];
                if ($roll <= $share) {
                    $type = $name;
                    break;
                }
                $roll -= $share;
            }
            $profiles[$enrollment->student_id] = [
                'type' => $type,
                'final' => $enrollment->department->years >= 2 && $enrollment->grade >= $enrollment->department->years,
                'class_id' => $enrollment->school_class_id,
            ];
        }

        return $profiles;
    }

    // 1日分の記録
    /**
     * @param  Collection<int, Subject>  $subjects
     * @param  array<int, array{type: string, final: bool, class_id: int|null}>  $profiles
     * @param  float  $progress  年度のどのあたりか（0 … 初め、1 … 終わり）
     * @return list<array<string, mixed>>
     */
    private function day(Collection $subjects, CarbonImmutable $day, array $profiles, float $progress): array
    {
        $rows = [];
        $daily = []; // 生徒ID => 1日中の状態（休む日・公欠の日は、その日の授業がすべて同じ）
        foreach ($subjects as $subject) {
            foreach ($subject->periodsOn($day) as $period) {
                $classIds = $subject->classIdsOn($day, $period);
                foreach ($subject->students as $student) {
                    $profile = $profiles[$student->id] ?? null;
                    if ($profile === null || ($classIds !== [] && $profile['class_id'] !== null && ! in_array($profile['class_id'], $classIds, true))) {
                        continue;
                    }
                    [, , $first, $last, $late] = self::TYPES[$profile['type']];
                    $excused = $profile['final'] && $day->month >= 6 && $day->month <= 10 ? self::EXCUSED_FINAL : self::EXCUSED;
                    $daily[$student->id] ??= match (true) {
                        $this->chance($excused) => 'excused',
                        $this->chance($first + ($last - $first) * $progress) => 'absent',
                        default => 'here',
                    };
                    $status = $daily[$student->id] === 'here' ? ($this->chance($late) ? 'late' : 'present') : $daily[$student->id];
                    if ($status === 'absent') {
                        continue; // 記録なし（欠席に数える）
                    }
                    // 打刻の時刻：出席は開始30分前〜開始時刻、遅刻は開始のあと
                    $start = $day->setTimeFromTimeString((string) config("school.periods.{$period}.start"));
                    $time = match ($status) {
                        'present' => $start->subSeconds(fake()->numberBetween(0, 30 * 60)),
                        'late' => $start->addSeconds(fake()->numberBetween(60, 40 * 60)),
                        default => null,
                    };
                    $rows[] = [
                        'student_id' => $student->id,
                        'subject_id' => $subject->id,
                        'date' => $day->toDateString(),
                        'period' => $period,
                        'status' => $status,
                        'method' => $time !== null ? 'card' : 'manual',
                        'teacher_id' => $time !== null ? null : $subject->teachers->first()?->id,
                        'checked_at' => $time,
                        'created_at' => $time ?? $day->setTime(8, 30),
                        'updated_at' => $time ?? $day->setTime(8, 30),
                    ];
                }
            }
        }

        return $rows;
    }

    private function chance(float $percent): bool
    {
        return fake()->randomFloat(3, 0, 100) < $percent;
    }
}
