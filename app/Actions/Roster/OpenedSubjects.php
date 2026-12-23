<?php

declare(strict_types=1);

namespace App\Actions\Roster;

/**
 * 生徒・クラスの編集画面を開いたときの、受講する授業と、授業ごとの教室（画面の subjects_before。ReadsOpenedSubjects）
 *   保存するときは、これと送られてきた内容を比べて、その画面で変えた分だけを反映する（SyncStudentSubjects・SyncClassSubjects）
 *   送られてきた内容にそのままそろえると、画面を開いている間にほかの画面で足した授業を、知らせずに外してしまうため
 */
final readonly class OpenedSubjects
{
    /**
     * @param  list<int>  $ids  受講していた授業
     * @param  array<int, array<int, int|null>>  $rooms  授業ID => 曜日 => 教室ID（「指定なし」なら null）
     */
    public function __construct(
        public array $ids = [],
        public array $rooms = [],
    ) {}

    // 画面に入れておく JSON から読む（形が違う値は除く）
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];

        $rooms = [];
        foreach ((array) ($data['rooms'] ?? []) as $subjectId => $days) {
            foreach ((array) $days as $day => $classroomId) {
                if (is_int($subjectId) && is_int($day)) {
                    $rooms[$subjectId][$day] = is_numeric($classroomId) ? (int) $classroomId : null;
                }
            }
        }

        return new self(
            array_values(array_map('intval', array_filter((array) ($data['ids'] ?? []), 'is_numeric'))),
            $rooms,
        );
    }

    /**
     * 画面に入れておく JSON
     *
     * @param  array<array-key, int>  $ids
     * @param  array<int, array<int, int|string>>  $rooms  授業ID => 曜日 => 教室ID（「指定なし」なら ''）
     */
    public static function toJson(array $ids, array $rooms): string
    {
        return json_encode(['ids' => array_values($ids), 'rooms' => (object) array_map(static fn (array $days): object => (object) $days, $rooms)], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<int>  $subjectIds  送られてきた、受講する授業
     * @return list<int> この画面で足した授業
     */
    public function added(array $subjectIds): array
    {
        return array_values(array_diff($subjectIds, $this->ids));
    }

    /**
     * @param  list<int>  $subjectIds  送られてきた、受講する授業
     * @return list<int> この画面で外した授業
     */
    public function removed(array $subjectIds): array
    {
        return array_values(array_diff($this->ids, $subjectIds));
    }

    /**
     * 画面を開いたあとで、ほかの画面から足された・外された授業（この画面で同じように変えた授業は除く）
     *
     * @param  list<int>  $current  保存する前の、いまの授業
     * @param  list<int>  $changed  この画面で変えた授業
     * @return list<int>
     */
    public function changedElsewhere(array $current, array $changed): array
    {
        return array_values(array_diff([...array_diff($current, $this->ids), ...array_diff($this->ids, $current)], $changed));
    }

    // この画面で教室を変えたか（$sent … 送られてきた教室。「指定なし」なら null）
    public function changedRoom(int $subjectId, int $day, ?int $sent): bool
    {
        return ($this->rooms[$subjectId][$day] ?? null) !== $sent;
    }
}
