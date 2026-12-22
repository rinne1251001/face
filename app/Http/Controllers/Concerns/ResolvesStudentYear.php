<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Student;
use Illuminate\Http\Request;

/**
 * 生徒の画面（編集・保存・削除）の年度と、その年度の在籍
 *   Admin\StudentController と、生徒の保存の入力チェック（Requests\Admin\StudentRequest）で同じ決め方をするため、ここにまとめる
 *   使うクラスは UsesAcademicYear も使う（yearOrFail()）
 */
trait ResolvesStudentYear
{
    // 生徒の画面の年度。指定がなければ、今年度に在籍していれば今年度、いなければその生徒が在籍していた最後の年度
    // （顔写真の登録画面などから、年度を付けずに編集画面へ来たときのため）
    protected function yearOfStudent(Request $request, Student $student): AcademicYear
    {
        if ($request->filled('year')) {
            return $this->yearOrFail($request);
        }

        $current = AcademicYear::current();
        if ($current && $student->enrollments()->where('academic_year_id', $current->id)->exists()) {
            return $current;
        }

        $latest = AcademicYear::query()
            ->whereHas('enrollments', fn ($e) => $e->where('student_id', $student->id))
            ->orderByDesc('year')
            ->first();
        abort_if($latest === null, 404, 'この生徒はどの年度にも在籍していません。');

        return $latest;
    }

    // その年度の在籍（その年度に在籍していない生徒なら 404）
    protected function enrollmentOrFail(Student $student, AcademicYear $year): Enrollment
    {
        return $student->enrollments()->where('academic_year_id', $year->id)->firstOrFail();
    }
}
