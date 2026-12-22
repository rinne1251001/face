<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Auth\Access\Response;

// 教師が生徒について、何をしてよいか（ルートの ->can('viewAnalysis', 'student') で使う。既定のガードは teacher）
final class StudentPolicy
{
    // 生徒の分析を見る：今年度の受け持ちクラスの生徒か、今年度の担当授業の受講生
    //   前の年度に受け持った・担当しただけの生徒は見られない（分析の画面は今年度の出欠を出すため）
    //   担当授業の受講生というだけなら、画面に出すのは自分の担当授業の分だけ（AnalysisController::showStudent()）
    public function viewAnalysis(Teacher $teacher, Student $student): Response
    {
        $yearId = AcademicYear::currentOrNewest()?->id;
        if ($yearId === null) {
            return Response::deny('年度が登録されていません。');
        }

        $allowed = self::isHomeroomTeacher($teacher, $student, $yearId)
            || $teacher->subjects()
                ->where('subjects.academic_year_id', $yearId)
                ->whereHas('students', fn ($s) => $s->whereKey($student->id))
                ->exists();

        return $allowed ? Response::allow() : Response::deny('この生徒の受け持ち・担当ではありません。');
    }

    // その年度に、この生徒のクラスを受け持っているか（担任なら、生徒の全部の授業の出欠を見られる）
    public static function isHomeroomTeacher(Teacher $teacher, Student $student, int $yearId): bool
    {
        return $teacher->schoolClasses()
            ->where('school_classes.academic_year_id', $yearId)
            ->whereHas('enrollments', fn ($e) => $e->where('student_id', $student->id)->where('academic_year_id', $yearId))
            ->exists();
    }
}
