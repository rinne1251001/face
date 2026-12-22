<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SchoolClass;
use App\Models\Teacher;
use Illuminate\Auth\Access\Response;

// 教師がクラスについて、何をしてよいか（ルートの ->can('…', 'schoolClass' または 'class') で使う。既定のガードは teacher）
final class SchoolClassPolicy
{
    // クラスの出席状況・分析を見る
    public function view(Teacher $teacher, SchoolClass $schoolClass): Response
    {
        return $this->homeroom($teacher, $schoolClass);
    }

    // 担任が表から出欠を変える
    public function manageAttendance(Teacher $teacher, SchoolClass $schoolClass): Response
    {
        return $this->homeroom($teacher, $schoolClass);
    }

    private function homeroom(Teacher $teacher, SchoolClass $schoolClass): Response
    {
        return $teacher->hasSchoolClass($schoolClass)
            ? Response::allow()
            : Response::deny('このクラスの受け持ちではありません。');
    }
}
