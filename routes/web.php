<?php

declare(strict_types=1);

use App\Http\Controllers\Admin;
use App\Http\Controllers\Camera;
use App\Http\Controllers\RemoteCheckinController;
use App\Http\Controllers\Teacher;
use App\Http\Middleware\EnsureCameraCanLogin;
use App\Http\Middleware\EnsureTeacherCanLogin;
use App\Http\Middleware\LimitCheckinTime;
use App\Http\Middleware\RequireRemoteTicket;
use App\Http\Middleware\RestrictAdminIps;
use App\Http\Middleware\UnpackLargeTables;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// 実験用ページは開発環境だけ
if (app()->environment('local')) {
    require __DIR__.'/dev.php';
}

// トップページは教師のホームへ（ログインしていなければ教師のログイン画面へ）
Route::redirect('/', '/teacher');

/*
|--------------------------------------------------------------------------
| 管理者（/admin/...）
|--------------------------------------------------------------------------
| ルート名はすべて admin. で始まる（例：admin.students.index）
| 開ける接続元は .env の ADMIN_ALLOWED_IPS で絞れる（ログイン画面も含む。RestrictAdminIps）
| * ならどこからでも開ける。空なら、本番ではだれも開けない（開発の環境では絞らない）
*/
Route::prefix('admin')->name('admin.')->middleware(RestrictAdminIps::class)->group(function () {
    Route::middleware('guest:admin')->group(function () {
        Route::get('login', [Admin\LoginController::class, 'show'])->name('login');
        Route::post('login', [Admin\LoginController::class, 'login'])->middleware('throttle:login');
    });

    // auth.session … パスワードが変わったら、ほかの端末のログインを終わらせる（AuthenticateSession）
    Route::middleware(['auth:admin', 'auth.session'])->group(function () {
        Route::redirect('/', '/admin/students');
        Route::post('logout', [Admin\LoginController::class, 'logout'])->name('logout');

        // 個人情報で検索する一覧（生徒・入校証・顔写真・そっくり・照合ログ）の検索フォーム。検索の文字は URL に出さない
        Route::post('searches/{list}', [Admin\SearchController::class, 'store'])->name('searches.store')->whereIn('list', array_keys(Admin\SearchController::LISTS));

        // 生徒
        Route::get('students/bulk', [Admin\StudentController::class, 'bulkCreate'])->name('students.bulk.create');
        // UnpackLargeTables … 1つの JSON にまとめて送られた大きな表を、ふつうの項目に戻す（項目の多い、この画面と、授業の登録・編集、年度更新だけ）
        Route::post('students/bulk', [Admin\StudentController::class, 'bulkStore'])->name('students.bulk.store')->middleware(UnpackLargeTables::class);
        Route::resource('students', Admin\StudentController::class);
        // 年度の途中の休学・退学（生徒の編集画面の下から登録・取り消し）
        Route::post('students/{student}/leaves', [Admin\StudentLeaveController::class, 'store'])->name('students.leaves.store');
        Route::patch('student-leaves/{studentLeave}', [Admin\StudentLeaveController::class, 'update'])->name('students.leaves.update');
        Route::delete('student-leaves/{studentLeave}', [Admin\StudentLeaveController::class, 'destroy'])->name('students.leaves.destroy');

        // 顔写真
        Route::get('faces', [Admin\FaceSampleController::class, 'index'])->name('faces.index');
        Route::get('faces/lookalikes', [Admin\FaceSampleController::class, 'lookalikes'])->name('faces.lookalikes');
        Route::get('students/{student}/faces', [Admin\FaceSampleController::class, 'create'])->name('faces.create');
        Route::post('students/{student}/faces', [Admin\FaceSampleController::class, 'store'])->name('faces.store');
        Route::get('face-samples/{faceSample}/image', [Admin\FaceSampleController::class, 'image'])->name('faces.image');
        Route::delete('face-samples/{faceSample}', [Admin\FaceSampleController::class, 'destroy'])->name('faces.destroy');

        // クラス・授業・教室・教師・学科
        Route::resource('classes', Admin\SchoolClassController::class)->parameters(['classes' => 'schoolClass']);
        Route::resource('subjects', Admin\SubjectController::class)->middlewareFor(['store', 'update'], UnpackLargeTables::class);
        Route::resource('rooms', Admin\ClassroomController::class);
        Route::resource('teachers', Admin\TeacherController::class);
        Route::resource('departments', Admin\DepartmentController::class);  // 修業年限は、年度更新の卒業の判定に使う
        Route::resource('cameras', Admin\CameraController::class);

        // 時間割（祝日は自動。休校・振替・変則授業はここで登録する）
        Route::get('schedules', [Admin\ScheduleController::class, 'index'])->name('schedules.index');
        Route::get('schedules/create', [Admin\ScheduleController::class, 'create'])->name('schedules.create');
        Route::post('schedules/days', [Admin\ScheduleController::class, 'storeDay'])->name('schedules.days.store');
        Route::delete('schedules/days/{calendarDay}', [Admin\ScheduleController::class, 'destroyDay'])->name('schedules.days.destroy');
        Route::post('schedules/special-classes', [Admin\ScheduleController::class, 'storeSpecialClass'])->name('schedules.special-classes.store');
        Route::delete('schedules/special-classes/{specialClass}', [Admin\ScheduleController::class, 'destroySpecialClass'])->name('schedules.special-classes.destroy');

        // クラスごとの授業変更
        Route::get('schedules/lessons', [Admin\ScheduleController::class, 'lessons'])->name('schedules.lessons');
        Route::post('schedules/lesson-changes', [Admin\ScheduleController::class, 'storeLessonChange'])->name('schedules.lesson-changes.store');
        Route::delete('schedules/lesson-changes/{group}', [Admin\ScheduleController::class, 'destroyLessonChange'])->name('schedules.lesson-changes.destroy')->whereUuid('group');

        // 照合
        Route::get('matches', [Admin\MatchController::class, 'index'])->name('matches.index');
        Route::get('matches/link', [Admin\MatchController::class, 'link'])->name('matches.link');

        // 照合テスト（しきい値の調整用）
        Route::get('face/match', [Admin\FaceMatchController::class, 'show'])->name('face.match.show');
        Route::post('face/match', [Admin\FaceMatchController::class, 'match'])->name('face.match.run')->middleware('throttle:face-match');
        Route::get('face/match/logs', [Admin\FaceMatchController::class, 'logs'])->name('face.match.logs');      // 照合ログの表の中身
        Route::post('face/match/log', [Admin\FaceMatchController::class, 'toggleLog'])->name('face.match.log');  // ログを取る／取らないの切り替え

        // cards/match は、resource の cards/{card} より先に書く（後に書くと「match」が入校証のIDとして扱われ、404 になる）
        Route::get('cards/match', [Admin\CardMatchController::class, 'show'])->name('cards.match.show');
        Route::post('cards/match', [Admin\CardMatchController::class, 'touch'])->name('cards.match.touch')->middleware('throttle:card-match');
        Route::post('cards/match/students', [Admin\CardMatchController::class, 'students'])->name('cards.match.students')->middleware('throttle:card-match');
        Route::post('cards/match/link', [Admin\CardMatchController::class, 'link'])->name('cards.match.link')->middleware('throttle:card-match');
        Route::resource('cards', Admin\StudentCardController::class);

        // 年度（一覧と年度更新）
        Route::get('years', [Admin\AcademicYearController::class, 'index'])->name('years.index');
        Route::get('years/create', [Admin\AcademicYearController::class, 'create'])->name('years.create');
        Route::post('years', [Admin\AcademicYearController::class, 'store'])->name('years.store')->middleware(UnpackLargeTables::class);
        // 過去の年度の「編集を許可」と「読み取り専用に戻す」
        Route::post('years/{academicYear}/unlock', [Admin\AcademicYearController::class, 'unlock'])->name('years.unlock');
        Route::post('years/{academicYear}/lock', [Admin\AcademicYearController::class, 'lock'])->name('years.lock');
    });
});

/*
|--------------------------------------------------------------------------
| 教師（/teacher/...）
|--------------------------------------------------------------------------
| ルート名はすべて teacher. で始まる（例：teacher.dashboard）
*/
Route::prefix('teacher')->name('teacher.')->group(function () {
    Route::middleware('guest:teacher')->group(function () {
        Route::get('login', [Teacher\LoginController::class, 'show'])->name('login');
        Route::post('login', [Teacher\LoginController::class, 'login'])->middleware('throttle:login');
    });

    // EnsureTeacherCanLogin … 「ログインできない」設定になった教師は、ログイン中でもログアウトさせる
    // auth.session … パスワードが変わったら、ほかの端末のログインを終わらせる（AuthenticateSession）
    // ->can('…', '…') … 担当の授業か・受け持ちのクラスか（App\Policies の SubjectPolicy・SchoolClassPolicy・StudentPolicy）
    //   既定のガードが teacher なので、can は教師で判定される
    Route::middleware(['auth:teacher', 'auth.session', EnsureTeacherCanLogin::class])->group(function () {
        Route::get('/', [Teacher\DashboardController::class, 'index'])->name('dashboard');
        Route::post('logout', [Teacher\LoginController::class, 'logout'])->name('logout');

        // 担当授業：一覧・詳細・出席一覧と、表からの出欠の変更
        Route::get('subjects', [Teacher\SubjectController::class, 'index'])->name('subjects.index');
        Route::get('subjects/{subject}', [Teacher\SubjectController::class, 'show'])
            ->name('subjects.show')
            ->can('view', 'subject');
        Route::get('subjects/{subject}/attendance', [Teacher\AttendanceController::class, 'attendance'])
            ->name('subjects.attendance')
            ->can('manageAttendance', 'subject');
        Route::put('subjects/{subject}/attendance', [Teacher\AttendanceController::class, 'update'])
            ->name('subjects.attendance.update')
            ->can('manageAttendance', 'subject');
        // 遅れて届いた打刻（要確認）を、まとめて確認済みにする
        Route::post('subjects/{subject}/attendance/review', [Teacher\AttendanceController::class, 'review'])
            ->name('subjects.attendance.review')
            ->can('manageAttendance', 'subject');

        // 出席受付（入校証をかざす → 顔認証）
        Route::get('subjects/{subject}/checkin', [Teacher\CheckinController::class, 'show'])
            ->name('checkin.show')
            ->can('takeAttendance', 'subject');
        // 顔認証で使う使い捨ての値（端末がまとめてもらっておく）
        // 受付の POST は、PHP が計算してよい秒数を短くする（端末が待つのをやめたあとも計算し続けないように。LimitCheckinTime）
        Route::post('subjects/{subject}/checkin/challenges', [Teacher\CheckinController::class, 'challenges'])
            ->name('checkin.challenges')
            ->middleware(['throttle:checkin', LimitCheckinTime::class])
            ->can('takeAttendance', 'subject');
        Route::post('subjects/{subject}/checkin/card', [Teacher\CheckinController::class, 'card'])
            ->name('checkin.card')
            ->middleware(['throttle:checkin', LimitCheckinTime::class])
            ->can('takeAttendance', 'subject');
        Route::post('subjects/{subject}/checkin', [Teacher\CheckinController::class, 'store'])
            ->name('checkin.store')
            ->middleware(['throttle:checkin', LimitCheckinTime::class])
            ->can('takeAttendance', 'subject');

        // 出席URL（授業の1コマに1本。生徒が自分の端末で出席を記録する。生徒が開く画面は、下の /remote/{token}）
        //   一覧と発行は、自分が担当している授業の分だけ（RemoteLinkRequest で確かめる）
        //   編集は、出席URLの授業の担当だけ（RemoteLinkPolicy）
        Route::get('remote-links', [Teacher\RemoteLinkController::class, 'index'])->name('remote-links.index');
        Route::get('remote-links/create', [Teacher\RemoteLinkController::class, 'create'])->name('remote-links.create');
        Route::post('remote-links', [Teacher\RemoteLinkController::class, 'store'])->name('remote-links.store');
        Route::get('remote-links/{remoteLink}/edit', [Teacher\RemoteLinkController::class, 'edit'])
            ->name('remote-links.edit')
            ->can('update', 'remoteLink');
        Route::put('remote-links/{remoteLink}', [Teacher\RemoteLinkController::class, 'update'])
            ->name('remote-links.update')
            ->can('update', 'remoteLink');

        // 受け持ちクラスの出席状況
        Route::get('classes', [Teacher\ClassController::class, 'index'])->name('classes.index');
        Route::get('classes/{schoolClass}', [Teacher\ClassController::class, 'show'])
            ->name('classes.show')
            ->can('view', 'schoolClass');
        Route::put('classes/{schoolClass}/attendance', [Teacher\ClassController::class, 'update'])
            ->name('classes.attendance.update')
            ->can('manageAttendance', 'schoolClass'); // 担任による出欠の変更
        Route::post('classes/{schoolClass}/attendance/review', [Teacher\ClassController::class, 'review'])
            ->name('classes.attendance.review')
            ->can('manageAttendance', 'schoolClass'); // 担任による、遅れて届いた打刻の確認

        // 設定（パスワードの変更）
        Route::get('settings', [Teacher\SettingController::class, 'index'])->name('settings.index');
        Route::get('settings/password', [Teacher\SettingController::class, 'editPassword'])->name('settings.password.edit');
        Route::put('settings/password', [Teacher\SettingController::class, 'updatePassword'])
            ->name('settings.password.update')
            ->middleware('throttle:password'); // 今のパスワードを総当たりで試されないように、1分に5回まで

        // 分析
        Route::get('analyses', [Teacher\AnalysisController::class, 'index'])->name('analyses.index');
        Route::get('analyses/class/{class}', [Teacher\AnalysisController::class, 'showClass'])
            ->name('analyses.class')
            ->can('view', 'class');
        Route::get('analyses/student/{student}', [Teacher\AnalysisController::class, 'showStudent'])
            ->name('analyses.student')
            ->can('viewAnalysis', 'student');
        Route::get('analyses/subject/{subject}', [Teacher\AnalysisController::class, 'showSubject'])
            ->name('analyses.subject')
            ->can('view', 'subject');
    });
});

/*
|--------------------------------------------------------------------------
| カメラ（/camera/...）
|--------------------------------------------------------------------------
| ルート名はすべて camera. で始まる（例：camera.dashboard）
*/
Route::prefix('camera')->name('camera.')->group(function () {
    Route::middleware('guest:camera')->group(function () {
        Route::get('login', [Camera\LoginController::class, 'show'])->name('login');
        Route::post('login', [Camera\LoginController::class, 'login'])->middleware('throttle:login');
    });

    // EnsureCameraCanLogin … 「ログインできない」設定になったカメラは、ログイン中でもログアウトさせる
    // auth.session … 管理者がカメラのパスワードを変えたら、ログイン中のカメラもログアウトにする（AuthenticateSession）
    // カメラの画面のセッションは、先生・管理者とは別のクッキー（UseCameraSessionCookie）
    Route::middleware(['auth:camera', 'auth.session', EnsureCameraCanLogin::class])->group(function () {
        // 出席受付（どの授業の受付かは、時刻と教室で自動で決まる）
        Route::get('/', [Camera\MatchController::class, 'index'])->name('match');
        Route::get('lessons', [Camera\MatchController::class, 'lessons']) // 画面の上の「いまの授業」
            ->name('lessons')
            ->middleware('throttle:camera-lessons'); // 読み直しのたびに照合の準備の後処理が動くので、回数を絞る
        // 顔認証で使う使い捨ての値（端末がまとめてもらっておく）
        // 受付の POST は、PHP が計算してよい秒数を短くする（端末が待つのをやめたあとも計算し続けないように。LimitCheckinTime）
        Route::post('checkin/challenges', [Camera\MatchController::class, 'challenges'])
            ->name('checkin.challenges')
            ->middleware(['throttle:camera-checkin', LimitCheckinTime::class]);
        Route::post('checkin/card', [Camera\MatchController::class, 'card'])
            ->name('checkin.card')
            ->middleware(['throttle:camera-checkin', LimitCheckinTime::class]);
        Route::post('checkin', [Camera\MatchController::class, 'store'])
            ->name('checkin.store')
            ->middleware(['throttle:camera-checkin', LimitCheckinTime::class]);
        // 受付の一時停止・方法の切り替えと、ログアウトは、パスワードがいる（間違えた回数は CameraUnlock が数える）
        Route::post('mode', [Camera\MatchController::class, 'mode'])->name('mode');
        Route::post('logout', [Camera\LoginController::class, 'logout'])->name('logout');
    });
});

/*
|--------------------------------------------------------------------------
| 出席URL（/remote/{token}）
|--------------------------------------------------------------------------
| 生徒が自分の端末（在宅・教室）で出席を記録する画面。ログインはいらない（どの授業のどのコマかは、URL の乱数 token で決まる）
| ルート名はすべて remote. で始まる。流れは RemoteCheckinController を参照
| 整理券：画面を開くと、署名付きのクッキーを配る（RemoteTicket）。送信は、整理券を持っているブラウザからだけ受け付ける（RequireRemoteTicket）
| 回数制限：学籍番号とキーワード（throttle:remote-identify）・顔認証（throttle:remote-checkin）とも、整理券ごと
|   教室では、生徒みんなが学校の同じ接続元（IP）から送るので、接続元では数えない（1人が送り続けるだけで、全員が止まるため。config/school.php の rate_limits）
|   整理券のない送信・同じ整理券での送り過ぎは、アプリに届く前に nginx が断る（docs/operations.md）
*/
Route::prefix('remote/{remoteLink:token}')
    ->name('remote.')
    ->whereAlphaNumeric('remoteLink')
    ->group(function () {
        // 画面を開くだけなら、セッションを作らない（開くだけで、セッションのファイルが増え続けないように。画面でも使っていない）
        Route::get('/', [RemoteCheckinController::class, 'show'])
            ->name('show')
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);
        Route::post('identify', [RemoteCheckinController::class, 'identify'])
            ->name('identify')
            ->middleware([RequireRemoteTicket::class, 'throttle:remote-identify', LimitCheckinTime::class]);
        Route::post('checkin', [RemoteCheckinController::class, 'store'])
            ->name('checkin')
            ->middleware([RequireRemoteTicket::class, 'throttle:remote-checkin', LimitCheckinTime::class]);
    });
