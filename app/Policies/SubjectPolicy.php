<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Subject;
use App\Models\Teacher;
use Illuminate\Auth\Access\Response;

// 教師が授業について、何をしてよいか（ルートの ->can('…', 'subject') で使う。既定のガードは teacher）
//   どれも「この授業の担当か」で決まるが、することごとに分けておく（あとで条件を変えやすく、テストで1つずつ確かめられる）
final class SubjectPolicy
{
    // 授業の詳細・分析を見る
    public function view(Teacher $teacher, Subject $subject): Response
    {
        return $this->teaches($teacher, $subject);
    }

    // 出席受付（入校証・顔認証）
    public function takeAttendance(Teacher $teacher, Subject $subject): Response
    {
        return $this->teaches($teacher, $subject);
    }

    // 出席一覧を見て、表から出欠を変える
    public function manageAttendance(Teacher $teacher, Subject $subject): Response
    {
        return $this->teaches($teacher, $subject);
    }

    private function teaches(Teacher $teacher, Subject $subject): Response
    {
        return $teacher->teachesSubject($subject)
            ? Response::allow()
            : Response::deny('この授業の担当ではありません。');
    }
}
