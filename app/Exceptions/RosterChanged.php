<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * 授業の画面を開いている間に、ほかの画面から受講生が変わっていた（SyncSubjectStudents）
 *   そのまま保存すると、ほかの管理者が足した生徒を外してしまうので、何も保存しないで、画面に戻して知らせる
 *   （Admin\SubjectController::update()。出欠の表の「画面を開いたあとで変わったセルは上書きしない」と同じ考え方）
 */
final class RosterChanged extends RuntimeException
{
    /**
     * @param  list<int>  $added  画面を開いたあとで受講生になった生徒
     * @param  list<int>  $removed  画面を開いたあとで受講生でなくなった生徒
     * @param  list<int>  $current  いまの受講生
     */
    public function __construct(
        public readonly array $added,
        public readonly array $removed,
        public readonly array $current,
    ) {
        parent::__construct('画面を開いている間に、受講生が変わりました。');
    }
}
