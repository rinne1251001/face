<?php

namespace App\Http\Controllers\Admin;

use App\Models\Camera;
use App\Models\Classroom;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MatchController extends Controller
{
    public function link(): View
    {
        return view('admin.matches.link');
    }

    public function index(): View
    {
        return view('admin.matches.index');
    }
}