<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Actions\Roster\OpenedSubjects;

/**
 * 生徒・クラスの編集画面を開いたときの、受講する授業（StudentRequest・SchoolClassRequest で共通）
 *   subjects_before … JSON の {"ids": [授業ID, …], "rooms": {授業ID: {曜日: 教室ID}}}（partials.subject-picker）
 *   編集のときは必ずいる。送ってこないのは、更新する前に開いた古い画面なので、保存しない
 *   （どの授業をその画面で外したのかがわからず、ほかの画面で足した授業を外してしまうかもしれないため）
 *   使うクラスは FormRequest
 */
trait ReadsOpenedSubjects
{
    /** @return array<string, list<mixed>> */
    protected function openedSubjectsRules(bool $editing): array
    {
        return ['subjects_before' => [$editing ? 'required' : 'nullable', 'json']];
    }

    /** @return array<string, string> */
    protected function openedSubjectsMessages(): array
    {
        $message = '画面が古いため、保存しませんでした。ページを再読み込みしてから、もう一度変更してください。';

        return ['subjects_before.required' => $message, 'subjects_before.json' => $message];
    }

    // 追加のときは空（送られてきた授業は、どれもこの画面で足したもの）
    public function openedSubjects(): OpenedSubjects
    {
        return $this->filled('subjects_before')
            ? OpenedSubjects::fromJson($this->string('subjects_before')->toString())
            : new OpenedSubjects;
    }
}
