<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

// 遅れて届いた打刻（needs_review）を、まとめて確認済みにする
//   （Teacher\AttendanceController::review・Teacher\ClassController::review。送られてくるのは、表の日付だけ）
class ReviewAttendanceRequest extends AttendanceDateRequest {}
