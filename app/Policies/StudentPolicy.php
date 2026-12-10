<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Auth\Access\Response;

// 教師が生徒について、何をしてよいか（ルートの ->can('viewAnalysis', 'student') で使う。既定のガードは teacher）
final class StudentPolicy
{
    // 生徒の分析を見る：受け持ちクラスの生徒か、担当授業の受講生
    public function viewAnalysis(Teacher $teacher, Student $student): Response
    {
        $allowed = $teacher->schoolClasses()->whereHas('enrollments', fn ($e) => $e->where('student_id', $student->id))->exists()
            || $teacher->subjects()->whereHas('students', fn ($s) => $s->whereKey($student->id))->exists();

        return $allowed ? Response::allow() : Response::deny('この生徒の受け持ち・担当ではありません。');
    }
}