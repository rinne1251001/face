<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\RemoteLink;
use App\Models\Teacher;
use Illuminate\Auth\Access\Response;

// 教師が出席URLについて、何をしてよいか（ルートの ->can('update', 'remoteLink') で使う。既定のガードは teacher）
//   出席URLの授業の担当なら、ほかの先生が発行した出席URLでも編集できる（出席受付と同じ。SubjectPolicy::takeAttendance()）
final class RemoteLinkPolicy
{
    // 出席URLの編集（受付時間・キーワード・授業・日付・時限）と、記録した出席の一覧を見る
    public function update(Teacher $teacher, RemoteLink $remoteLink): Response
    {
        $subject = $remoteLink->subject;

        return $subject !== null && $teacher->teachesSubject($subject)
            ? Response::allow()
            : Response::deny('この授業の担当ではありません。');
    }
}
