<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Controller;
use App\Models\Teacher;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

// 教師の設定
class SettingController extends Controller
{
    use CurrentTeacher; // currentTeacher()（ログイン中の教師）
    // 設定一覧画面
    public function index(): View
    {
        return view('teacher.settings.index');
    }

    // パスワード変更の画面
    public function editPassword(): View
    {
        return view('teacher.settings.password');
    }

    // パスワードを変更する処理
    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            // current_password:teacher … ログイン中の教師の、今のパスワードと一致するか
            'current_password' => ['bail', 'required', 'string', 'current_password:teacher'], // bail … 文字でなければ、照合の前に止める
            // confirmed … password_confirmation（確認用）と同じか
            // different … 今のパスワードと同じものは使えない
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed', 'different:current_password'],
        ], [
            'current_password.current_password' => '現在のパスワードが正しくありません。',
        ], [
            'password' => '新しいパスワード',
        ]);

        $teacher = $this->currentTeacher($request);
        /** @var SessionGuard $guard */
        $guard = Auth::guard('teacher');
        // この端末で「ログイン状態を保持」を使っているか（使っていれば、新しいトークンでクッキーを出し直す）
        $remembered = $request->cookies->has($guard->getRecallerName());

        // Teacher モデルの casts で 'password' => 'hashed' にしているので、自動でハッシュ化して保存される
        // パスワードが変わると remember_token も作り直される（RotatesRememberToken）。
        // ほかの端末のセッションは、ルートの auth.session（AuthenticateSession）が次のアクセスでログアウトにする
        $teacher->update(['password' => $data['password']]);

        // この端末はログインしたままにする（login() は、セッションIDの作り直しと、「ログイン状態を保持」のクッキーの出し直しもする）
        $guard->login($teacher, $remembered);
        $request->session()->regenerateToken();

        return redirect()->route('teacher.settings.index')->with('status', 'パスワードを変更しました。');
    }
}