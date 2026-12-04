<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MatchLog;
use Illuminate\View\View;

class MatchController extends Controller
{
    public function link(): View
    {
        return view('admin.matches.link');
    }

    // 照合ログの一覧（新しい順・50件ずつ）
    public function index(): View
    {
        $logs = MatchLog::with(['student', 'teacher', 'camera.classroom', 'attendance'])
            ->latest('created_at')
            ->latest('id') // 同じ時刻なら、あとに記録したほうが先
            ->paginate(50);

        return view('admin.matches.index', compact('logs'));
    }
}