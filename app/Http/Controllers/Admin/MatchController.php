<?php

namespace App\Http\Controllers\Admin;

use App\Models\Camera;
use App\Models\Classroom;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use App\Models\MatchLog;

class MatchController extends Controller
{
    public function link(): View
    {
        return view('admin.matches.link');
    }

    public function index()
    {
        $logs = MatchLog::with(['student', 'teacher', 'attendance'])
            ->latest('created_at')
            ->get();

        return view('admin.matches.index', compact('logs'));
    }

}