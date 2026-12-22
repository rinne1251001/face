<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Classroom;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// 週のカレンダー（partials.week-calendar）で、授業名の下に出す一言（WeekTimetable の build() に渡す $detail）
//   forClass()    … クラスのカレンダー：そのクラスの教室（クラスの詳細・担当クラス・クラスの分析）
//   forStudent()  … 生徒のカレンダー：その生徒の教室（生徒ごとに選んだ教室 → なければクラスの教室。生徒の詳細・生徒の分析）
//   forTeacher()  … 先生のカレンダー：その先生が担当する教室（教師の詳細・担当授業）
//   teachersIn()  … 教室のカレンダー：その日その教室を担当する先生（教室の詳細・カメラの詳細）
//
// 教室の決め方は、教室のカメラの受付と同じ（ClassroomLessons::roomIds()。時間割の「教室と担当教師」の行 → ホームルームの教室）
// 授業は schedules.rooms を読み込んでおく（読み込んでいないと、授業ごとに SQL が出る）
// 画面ごとに作る（コンテナから受け取る）：教室名・教師名・ホームルームの教室を、その画面のあいだだけ覚えておく
final class LessonPlaces
{
    private const SEPARATOR = '・'; // 教室・先生が2つ以上のときの区切り

    /** @var array<int, string>|null 教室ID => 教室名（最初に使うときに1回だけ読む） */
    private ?array $classroomNames = null;

    /** @var array<int, string>|null 教師ID => 名前（最初に使うときに1回だけ読む） */
    private ?array $teacherNames = null;

    /** @var array<int, Collection<int, int|null>> 年度ID => クラスID => ホームルームの教室ID */
    private array $homerooms = [];

    public function __construct(
        private ClassroomLessons $lessons,
        private SchoolCalendar $calendar,
    ) {}

    /**
     * クラスのカレンダー：そのクラスが受ける教室（クラス未定なら null を渡す。クラスを選ばない行の教室）
     *
     * @return Closure(Subject, Carbon, int): ?string
     */
    public function forClass(?int $classId): Closure
    {
        return fn (Subject $subject, Carbon $date, int $period): ?string => $this->roomNames($this->roomIds($subject, $date, $period, $classId));
    }

    /**
     * 生徒のカレンダー：その生徒の教室
     *   授業の画面・生徒の画面で、その生徒だけ別の教室を選んでいれば、その教室（subject_student_rooms。毎週の時間割の曜日ごと）
     *   選んでいなければ、生徒のクラスの教室（forClass() と同じ）
     *   振替の日は、時間割の曜日（例：月曜に水曜の時間割なら、水曜に選んだ教室）
     *
     * @return Closure(Subject, Carbon, int): ?string
     */
    public function forStudent(Student $student, ?int $classId): Closure
    {
        /** @var Collection<string, int> $own 「授業ID-曜日」 => 教室ID */
        $own = DB::table('subject_student_rooms')
            ->where('student_id', $student->id)
            ->get(['subject_id', 'day_of_week', 'classroom_id'])
            ->mapWithKeys(fn (object $row): array => ["{$row->subject_id}-{$row->day_of_week}" => (int) $row->classroom_id]);

        return function (Subject $subject, Carbon $date, int $period) use ($own, $classId): ?string {
            $day = $this->calendar->timetableDate($date)?->dayOfWeekIso;
            $mine = $day !== null ? $own->get("{$subject->id}-{$day}") : null;

            return $this->roomNames($mine !== null ? [$mine] : $this->roomIds($subject, $date, $period, $classId));
        };
    }

    /**
     * 先生のカレンダー：その先生が担当する教室
     *   その日の時間割の「教室と担当教師」の行のうち、その先生の行の教室
     *   その先生の行がなければ（担当教師を決めていない・変則授業・授業変更で移ってきた授業）、その時限に受けるクラスの教室すべて
     *
     * @return Closure(Subject, Carbon, int): ?string
     */
    public function forTeacher(int $teacherId): Closure
    {
        return function (Subject $subject, Carbon $date, int $period) use ($teacherId): ?string {
            $mine = $this->rowsOn($subject, $date, $period)->where('teacher_id', $teacherId)->pluck('classroom_id')->filter()->all();
            if ($mine !== []) {
                return $this->roomNames(array_values(array_map('intval', $mine)));
            }

            $ids = [];
            foreach ($subject->classIdsOn($date, $period) ?: [null] as $classId) {
                $ids = [...$ids, ...$this->roomIds($subject, $date, $period, $classId)];
            }

            return $this->roomNames($ids);
        };
    }

    /**
     * 教室のカレンダー：その日その教室を担当する先生
     *   その日の時間割の「教室と担当教師」の行のうち、この教室の行の担当教師
     *   その行がない・担当教師を決めていない（ホームルームの教室で受ける授業・変則授業など）ときは、授業の担当教師（授業の画面の「担当教師」）
     *
     * @return Closure(Subject, Carbon, int): ?string
     */
    public function teachersIn(int $classroomId): Closure
    {
        return function (Subject $subject, Carbon $date, int $period) use ($classroomId): ?string {
            $ids = $this->rowsOn($subject, $date, $period)->where('classroom_id', $classroomId)->pluck('teacher_id')->filter()->all();
            if ($ids === []) {
                $ids = $subject->loadMissing('teachers')->teachers->modelKeys();
            }

            return $this->teacherNames(array_values(array_map('intval', $ids)));
        };
    }

    // その日のその時限の、時間割の「教室と担当教師」の行（その日の毎週の時間割にない時限なら空）
    /** @return Collection<int, \App\Models\SubjectScheduleRoom> */
    private function rowsOn(Subject $subject, Carbon $date, int $period): Collection
    {
        $schedule = $subject->scheduleOn($date);

        return $schedule !== null && in_array($period, $schedule->periods(), true) ? $schedule->rooms : collect();
    }

    // あるクラスの教室（ClassroomLessons::roomIds() と同じ決め方。ホームルームの教室は年度ごとに1回だけ読む）
    /** @return list<int> */
    private function roomIds(Subject $subject, Carbon $date, int $period, ?int $classId): array
    {
        $this->homerooms[$subject->academic_year_id] ??= $this->lessons->homerooms($subject->academicYear);

        return $this->lessons->roomIds($subject, $date, $period, $classId, $this->homerooms[$subject->academic_year_id]);
    }

    // 教室IDを教室名にして、「・」でつなぐ（1つもなければ null … カレンダーには何も出さない）
    /** @param list<int> $ids */
    private function roomNames(array $ids): ?string
    {
        $this->classroomNames ??= Classroom::query()->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();

        return $this->join(array_map(fn (int $id): ?string => $this->classroomNames[$id] ?? null, $ids));
    }

    // 教師IDを名前にして、「・」でつなぐ（1人もいなければ null）
    /** @param list<int> $ids */
    private function teacherNames(array $ids): ?string
    {
        $this->teacherNames ??= Teacher::query()->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();

        return $this->join(array_map(fn (int $id): ?string => $this->teacherNames[$id] ?? null, $ids));
    }

    /** @param list<string|null> $names */
    private function join(array $names): ?string
    {
        $names = array_values(array_unique(array_filter($names, fn (?string $name): bool => $name !== null && $name !== '')));

        return $names === [] ? null : implode(self::SEPARATOR, $names);
    }
}
