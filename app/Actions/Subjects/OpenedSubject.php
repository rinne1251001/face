<?php

declare(strict_types=1);

namespace App\Actions\Subjects;

use App\Models\Subject;

/**
 * 授業の編集画面を開いたときの、クラスと、曜日ごとの「教室と担当教師」の行・受講生ごとの教室（画面の schedules_before）
 *   保存するときは、これと送られてきた内容を比べて、この画面で変えていない値は、いま保存してある値のままにする（merge()）
 *   そのまま保存すると、画面を開いている間に、クラスの画面や生徒の画面で変えた教室が、元に戻ってしまうため
 *   受講生が変わっていたときは、保存しないで知らせる（SyncSubjectStudents::ensureNotChanged()）。その確認のあとで使う
 *
 * @phpstan-type RoomRow array{school_class_id: int|null, classroom_id: int|null, teacher_id: int|null}
 */
final readonly class OpenedSubject
{
    /**
     * @param  list<int>  $classIds  受けるクラス
     * @param  array<int, list<RoomRow>>  $rooms  曜日 => 「教室と担当教師」の行
     * @param  array<int, array<int, int|null>>  $studentRooms  受講生ID => 曜日 => 教室ID（「指定なし」なら null）
     */
    public function __construct(
        public array $classIds,
        public array $rooms,
        public array $studentRooms,
    ) {}

    /**
     * いま保存してある値（画面を開いたときと、保存する直前に読む）
     *
     * @param  array<int, array<int, int>>  $studentRooms  SyncSubjectStudents::savedRooms()
     */
    public static function of(Subject $subject, array $studentRooms): self
    {
        $rooms = [];
        foreach ($subject->schedules()->with('rooms')->get() as $schedule) {
            $rooms[$schedule->day_of_week] = array_values($schedule->rooms
                ->map(static fn ($room): array => SubjectInput::roomRow($room->only(['school_class_id', 'classroom_id', 'teacher_id'])))
                ->all());
        }
        $classIds = $subject->schoolClasses()->pluck('school_classes.id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all();

        return new self(array_values($classIds), $rooms, $studentRooms);
    }

    // 画面に入れておく JSON から読む（形が違う値は除く）
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];

        $rooms = [];
        foreach ((array) ($data['rooms'] ?? []) as $day => $rows) {
            if (is_int($day)) {
                $rooms[$day] = array_values(array_map(SubjectInput::roomRow(...), array_filter((array) $rows, 'is_array')));
            }
        }
        $studentRooms = [];
        foreach ((array) ($data['student_rooms'] ?? []) as $studentId => $days) {
            foreach ((array) $days as $day => $classroomId) {
                if (is_int($studentId) && is_int($day)) {
                    $studentRooms[$studentId][$day] = is_numeric($classroomId) ? (int) $classroomId : null;
                }
            }
        }

        return new self(
            array_values(array_map('intval', array_filter((array) ($data['classes'] ?? []), 'is_numeric'))),
            $rooms,
            $studentRooms,
        );
    }

    // 画面に入れておく JSON
    public function toJson(): string
    {
        return json_encode([
            'classes' => $this->classIds,
            'rooms' => (object) $this->rooms,
            'student_rooms' => (object) array_map(static fn (array $days): object => (object) $days, $this->studentRooms),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * 送られてきた内容のうち、この画面で変えていない値を、いまの値（$current）にする
     *   クラス          … この画面で足した・外したクラスだけを変える
     *   クラスの行      … 教室・担当教師を1つずつ比べる（クラスごとに決めない授業 rooms_by_class = false なら、作らない）
     *   教室だけの行    … 1行ずつの対応がわからないので、曜日ごとにまとめて比べる
     *   受講生ごとの教室 … 受講生・曜日ごとに比べる
     *   曜日と時限は、この画面だけで変えるので、送られてきたとおりにする
     */
    public function merge(SubjectInput $input, self $current): SubjectInput
    {
        $added = array_diff($input->classIds, $this->classIds);
        $removed = array_diff($this->classIds, $input->classIds);
        $classIds = array_values(array_unique([...array_diff($current->classIds, $removed), ...$added]));

        $schedules = [];
        $roomsByDay = [];
        foreach ($input->schedules as $schedule) {
            $day = $schedule['day_of_week'];
            [$sent, $before, $saved] = [$schedule['rooms'], $this->rooms[$day] ?? [], $current->rooms[$day] ?? []];

            $rows = [];
            foreach ($input->attributes['rooms_by_class'] ? $classIds : [] as $classId) {
                $rows[] = self::mergeRow($classId, self::rowOf($sent, $classId), self::rowOf($before, $classId), self::rowOf($saved, $classId));
            }
            $sentRooms = self::roomOnly($sent);
            $rows = [...$rows, ...($sentRooms === self::roomOnly($before) && isset($current->rooms[$day]) ? self::roomOnly($saved) : $sentRooms)];

            $schedules[] = ['rooms' => $rows] + $schedule;
            $roomsByDay[$day] = array_values(array_filter(array_column($rows, 'classroom_id'), is_int(...)));
        }

        return new SubjectInput(
            $input->attributes,
            $schedules,
            $input->teacherIds,
            $classIds,
            $input->students === null ? null : ['rooms' => $this->mergeStudentRooms($input->students, $current, $roomsByDay)] + $input->students,
            $input->scheduleSince,
        );
    }

    /**
     * @param  RoomRow|null  $sent
     * @param  RoomRow|null  $before
     * @param  RoomRow|null  $saved
     * @return RoomRow
     */
    private static function mergeRow(int $classId, ?array $sent, ?array $before, ?array $saved): array
    {
        $empty = ['school_class_id' => $classId, 'classroom_id' => null, 'teacher_id' => null];
        if ($sent === null) {
            return $saved ?? $empty; // この画面に出ていなかったクラス（ほかの画面で足した）
        }
        if ($before === null || $saved === null) {
            return $sent;
        }

        return [
            'school_class_id' => $classId,
            'classroom_id' => $sent['classroom_id'] === $before['classroom_id'] ? $saved['classroom_id'] : $sent['classroom_id'],
            'teacher_id' => $sent['teacher_id'] === $before['teacher_id'] ? $saved['teacher_id'] : $sent['teacher_id'],
        ];
    }

    /**
     * @param  array{ids: list<int>, starts: array<int, string>, before: list<int>, never: bool, rooms: list<array{student_id: int, day_of_week: int, classroom_id: int}>}  $students  SubjectInput::$students
     * @param  array<int, list<int>>  $roomsByDay  曜日 => 選べる教室
     * @return list<array{student_id: int, day_of_week: int, classroom_id: int}>
     */
    private function mergeStudentRooms(array $students, self $current, array $roomsByDay): array
    {
        $sent = [];
        foreach ($students['rooms'] as $row) {
            $sent[$row['student_id']][$row['day_of_week']] = $row['classroom_id'];
        }

        $rows = [];
        foreach ($students['ids'] as $studentId) {
            foreach ($roomsByDay as $day => $rooms) {
                $value = $sent[$studentId][$day] ?? null;
                if ($value === ($this->studentRooms[$studentId][$day] ?? null)) {
                    $value = $current->studentRooms[$studentId][$day] ?? null;
                }
                if ($value !== null && in_array($value, $rooms, true)) {
                    $rows[] = ['student_id' => $studentId, 'day_of_week' => $day, 'classroom_id' => $value];
                }
            }
        }

        return $rows;
    }

    /**
     * @param  list<RoomRow>  $rows
     * @return RoomRow|null そのクラスの行
     */
    private static function rowOf(array $rows, int $classId): ?array
    {
        foreach ($rows as $row) {
            if ($row['school_class_id'] === $classId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  list<RoomRow>  $rows
     * @return list<RoomRow> 教室だけの行
     */
    private static function roomOnly(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => $row['school_class_id'] === null));
    }
}
