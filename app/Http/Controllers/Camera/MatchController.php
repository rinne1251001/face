<?php

namespace App\Http\Controllers\Camera;  // 例：Admin/FaceMatchController.phpなら「Admin」

// 必要なクラスや機能をインポートする
use App\Http\Controllers\Controller;
use Illuminate\View\View;

// クラス宣言
class MatchController extends Controller
{
    // 一覧画面
    public function index(): View
    {
        return view('camera.match');
    }
}