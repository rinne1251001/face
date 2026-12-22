<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\AcademicYear;
use App\Models\Department;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

// 一覧の「学科・学年・クラス」での絞り込み（入校証一覧・顔写真一覧・そっくり一覧で使う）
//   学科・学年・クラスは年度ごとの在籍（enrollments）に記録しているので、ある年度の在籍で絞り込む
//   画面の select は admin/partials/enrollment-filters.blade.php
trait FiltersByEnrollment
{
    // URL の ?department_id= ?grade= ?class_id= を読む（選んでいない・おかしな値なら 0）
    /** @return array{department_id: int, grade: int, class_id: int} */
    protected function enrollmentFilters(Request $request): array
    {
        $grade = $request->integer('grade');
        if ($grade < 1 || $grade > Department::maxYears()) {
            $grade = 0;
        }

        return [
            'department_id' => max(0, $request->integer('department_id')),
            'grade' => $grade,
            'class_id' => max(0, $request->integer('class_id')),
        ];
    }

    // 学科・学年・クラスのどれかを選んでいるか
    /** @param  array{department_id: int, grade: int, class_id: int}  $filters */
    protected function hasEnrollmentFilter(array $filters): bool
    {
        return $filters['department_id'] > 0 || $filters['grade'] > 0 || $filters['class_id'] > 0;
    }

    // 「その年度の在籍が、選んだ学科・学年・クラスに当てはまる」という条件
    //   使い方：->whereHas('student.enrollments', $this->enrollmentCondition($year, $filters))
    /** @param  array{department_id: int, grade: int, class_id: int}  $filters */
    protected function enrollmentCondition(AcademicYear $year, array $filters): Closure
    {
        return fn (Builder $e) => $e
            ->where('academic_year_id', $year->id)
            ->when($filters['department_id'] > 0, fn ($e) => $e->where('department_id', $filters['department_id']))
            ->when($filters['grade'] > 0, fn ($e) => $e->where('grade', $filters['grade']))
            ->when($filters['class_id'] > 0, fn ($e) => $e->where('school_class_id', $filters['class_id']));
    }

    // 学科・学年・クラスの select の選択肢（クラスは、その年度のクラスだけ）
    /** @return array<string, mixed> */
    protected function enrollmentFilterOptions(AcademicYear $year): array
    {
        return [
            'departments' => Department::orderBy('id')->get(),
            'maxGrade' => Department::maxYears(),
            'classes' => $year->schoolClasses()->orderBy('grade')->orderBy('name')->get(),
        ];
    }
}
