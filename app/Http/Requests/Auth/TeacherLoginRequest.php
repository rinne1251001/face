<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

// 教師のログイン（Teacher\LoginController::login）。チェックは管理者・カメラと同じ（LoginRequest）
class TeacherLoginRequest extends LoginRequest {}
