<?php

declare(strict_types=1);

namespace App\Actions\Roster;

use App\Models\Subject;

/**
 * 生徒・クラスの編集画面で、受講する授業がどう変わったか（SyncStudentSubjects・SyncClassSubjects の結果）。保存のあとのメッセージに出す
 */
final readonly class SubjectChanges
{
    private const NAMES = 5; // メッセージに出す授業の数

    /**
     * @param  array<int, int>  $added  足した授業ID => 受講生になった人数
     * @param  array<int, int>  $removed  外した授業ID => 受講生から外れた人数
     * @param  list<int>  $elsewhere  画面を開いたあとで、ほかの画面から足された・外された授業（そのままにした）
     * @param  bool  $countStudents  人数も出すか（クラスの画面）
     */
    public function __construct(
        public array $added,
        public array $removed,
        public array $elsewhere,
        private bool $countStudents,
    ) {}

    // 「保存しました。」のあとに足す文（何も変わっていなければ空）
    public function message(): string
    {
        $ids = [...array_keys($this->added), ...array_keys($this->removed), ...$this->elsewhere];
        if ($ids === []) {
            return '';
        }
        $names = Subject::query()->whereKey($ids)->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();

        return ($this->added === [] ? '' : '受講する授業に'.$this->listOf($this->added, $names).'を追加しました。')
            .($this->removed === [] ? '' : '受講する授業から'.$this->listOf($this->removed, $names).'を外しました。')
            .($this->elsewhere === [] ? '' : '画面を開いたあとで、ほかの画面から変わっていた授業（'.$this->listOf(array_fill_keys($this->elsewhere, null), $names).'）は、そのままにしました。');
    }

    /**
     * 「国語」（40人）・「数学」（38人） ほか2件
     *
     * @param  array<int, int|null>  $subjects  授業ID => 人数
     * @param  array<array-key, mixed>  $names  授業ID => 授業名（出す順）
     */
    private function listOf(array $subjects, array $names): string
    {
        $labels = [];
        foreach ($names as $id => $name) {
            if (array_key_exists($id, $subjects)) {
                $count = $subjects[$id];
                $labels[] = '「'.(is_string($name) ? $name : '').'」'.($this->countStudents && $count !== null ? "（{$count}人）" : '');
            }
        }
        $more = count($labels) - self::NAMES;

        return implode('・', array_slice($labels, 0, self::NAMES)).($more > 0 ? " ほか{$more}件" : '');
    }
}
