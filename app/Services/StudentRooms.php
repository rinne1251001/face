<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * 生徒ごとに選んだ教室（subject_student_rooms）と、それを使った「この生徒は、どの教室で受けるか」の決め方
 *   授業の画面の「生徒入力」と、生徒の画面の「受講する授業」の教室の列で、授業・曜日ごとに選ぶ（毎週の時間割の曜日）
 *
 * 決め方（roomsFor()）：その生徒が選んだ教室があれば、その教室だけ。なければ、生徒のクラスの教室（ClassroomLessons::roomIds()）
 *   次の2つは、どちらもここで決める（別々に書くと、生徒の画面に出ている教室のカメラで断られてしまうため）
 *     ・教室のカメラの受付（ClassroomLessons::forDay() → ClassroomLessonCache::attendsHere()）
 *     ・生徒のカレンダー（LessonPlaces::forStudent()）
 *
 * 曜日は、その日に使う時間割の曜日（振替の日は、時間割の曜日。例：月曜に水曜の時間割なら、水曜に選んだ教室）
 */
final readonly class StudentRooms
{
    private const TABLE = 'subject_student_rooms';

    public function __construct(private SchoolCalendar $calendar) {}

    /**
     * この生徒は、どの教室で受けるか
     *
     * @param  int|null  $ownRoomId  その生徒が、この授業・この曜日に選んだ教室（選んでいなければ null）
     * @param  list<int>  $classRoomIds  生徒のクラスの教室
     * @return list<int>
     */
    public static function roomsFor(?int $ownRoomId, array $classRoomIds): array
    {
        return $ownRoomId !== null ? [$ownRoomId] : $classRoomIds;
    }

    /**
     * その日の、授業ごとの「教室を選んだ受講生」（教室と、授業の年度のクラス）
     *   その日に受講していない生徒・授業の年度に在籍していない生徒は入れない（受付の対象にしない。LessonRoster と同じ）
     *
     * @param  list<int>  $subjectIds
     * @return array<int, array<int, array{room_id: int, class_id: int|null}>> 授業ID => 生徒ID => 教室とクラス（クラス未定なら null）
     */
    public function on(CarbonInterface $date, array $subjectIds): array
    {
        $day = $this->calendar->timetableDay($date);
        if ($day === null) {
            return []; // 祝日・休校（毎週の時間割を使わない日）
        }

        $rooms = [];
        foreach (array_chunk($subjectIds, 1000) as $chunk) {
            TakingPeriod::whereTaking(DB::table(self::TABLE), $date->toDateString())
                ->join('subjects', 'subjects.id', '=', self::TABLE.'.subject_id')
                ->join('student_subject', static fn (JoinClause $join): JoinClause => $join
                    ->on('student_subject.subject_id', '=', self::TABLE.'.subject_id')
                    ->on('student_subject.student_id', '=', self::TABLE.'.student_id'))
                ->join('enrollments', static fn (JoinClause $join): JoinClause => $join
                    ->on('enrollments.student_id', '=', self::TABLE.'.student_id')
                    ->on('enrollments.academic_year_id', '=', 'subjects.academic_year_id'))
                ->whereIn(self::TABLE.'.subject_id', $chunk)
                ->where(self::TABLE.'.day_of_week', $day)
                ->orderBy(self::TABLE.'.student_id')
                ->get([self::TABLE.'.subject_id', self::TABLE.'.student_id', self::TABLE.'.classroom_id', 'enrollments.school_class_id'])
                ->each(static function (object $row) use (&$rooms): void {
                    $rooms[self::id($row->subject_id)][self::id($row->student_id)] = [
                        'room_id' => self::id($row->classroom_id),
                        'class_id' => is_numeric($row->school_class_id) ? (int) $row->school_class_id : null,
                    ];
                });
        }

        return $rooms;
    }

    /**
     * 1人の生徒が選んだ教室（その生徒の分を、SQL 1回でまとめて読んでおく）
     *
     * @return Closure(int, CarbonInterface): ?int （授業ID, 日付）=> 選んだ教室（選んでいなければ null）
     */
    public function of(int $studentId): Closure
    {
        /** @var array<string, int> $own 「授業ID-曜日」 => 教室ID */
        $own = DB::table(self::TABLE)
            ->where('student_id', $studentId)
            ->get(['subject_id', 'day_of_week', 'classroom_id'])
            ->mapWithKeys(static fn (object $row): array => [self::id($row->subject_id).'-'.self::id($row->day_of_week) => self::id($row->classroom_id)])
            ->all();

        return fn (int $subjectId, CarbonInterface $date): ?int => $own["{$subjectId}-{$this->calendar->timetableDay($date)}"] ?? null;
    }

    // SQL の結果の数字（データベースによって、文字列で返ることがある）
    private static function id(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
