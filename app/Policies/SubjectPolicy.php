<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Subject;
use App\Models\Teacher;
use Illuminate\Auth\Access\Response;

final class SubjectPolicy
{
    public function takeAttendance(Teacher $teacher, Subject $subject): Response
    {
        return $teacher->teachesSubject($subject)
            ? Response::allow()
            : Response::deny('この授業の担当ではありません。');
    }
}