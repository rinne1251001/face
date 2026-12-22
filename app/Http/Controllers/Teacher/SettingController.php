<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\PasswordUpdateRequest;
use App\Models\Teacher;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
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
    //   入力のチェック（今のパスワードが合っているか・確認用と同じか）は PasswordUpdateRequest
    public function updatePassword(PasswordUpdateRequest $request): RedirectResponse
    {
        $teacher = $this->currentTeacher($request);
        /** @var SessionGuard $guard */
        $guard = Auth::guard('teacher');
        // この端末で「ログイン状態を保持」を使っているか（使っていれば、新しいトークンでクッキーを出し直す）
        $remembered = $request->cookies->has($guard->getRecallerName());

        // Teacher モデルの casts で 'password' => 'hashed' にしているので、自動でハッシュ化して保存される
        // パスワードが変わると remember_token も作り直される（RotatesRememberToken）。
        // ほかの端末のセッションは、ルートの auth.session（AuthenticateSession）が次のアクセスでログアウトにする
        $teacher->update(['password' => $request->newPassword()]);

        // この端末はログインしたままにする（login() は、セッションIDの作り直しと、「ログイン状態を保持」のクッキーの出し直しもする）
        $guard->login($teacher, $remembered);
        $request->session()->regenerateToken();

        return redirect()->route('teacher.settings.index')->with('status', 'パスワードを変更しました。');
    }
}
