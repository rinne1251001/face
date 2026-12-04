<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Teacher;
use App\Http\Controllers\Camera;
use App\Http\Controllers\TestController;
use App\Http\Middleware\EnsureCameraCanLogin;
use App\Http\Middleware\EnsureTeacherCanLogin;
use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| 実験用
|--------------------------------------------------------------------------
*/
// http://127.0.0.1:8000/tests
Route::view('/test', 'tests/test');
Route::view('/toduka', 'tests/toduka');
Route::view('/design1', 'tests/design1');
Route::view('/design2', 'tests/design2');
Route::view('/design3', 'tests/design3');
Route::view('/design4', 'tests/design4');
Route::view('/design5', 'tests/design5');
Route::view('/design6', 'tests/design6');
Route::view('/aaabbbccc', 'tests/aaa');

// TestController
Route::get('tests', [TestController::class, 'index'])->name('tests.index');

// ドボンゲームのページ
Route::get('/dobon', function () {
    return view('tests.dobon');
});

// トップページは教師のホームへ（ログインしていなければ教師のログイン画面へ）
Route::redirect('/', '/teacher');

/*
|--------------------------------------------------------------------------
| 管理者（/admin/...）
|--------------------------------------------------------------------------
| ルート名はすべて admin. で始まる（例：admin.students.index）
*/
Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('guest:admin')->group(function () {
        Route::get('login', [Admin\LoginController::class, 'show'])->name('login');
        Route::post('login', [Admin\LoginController::class, 'login'])->middleware('throttle:login');
    });

    Route::middleware('auth:admin')->group(function () {
        Route::redirect('/', '/admin/students');
        Route::post('logout', [Admin\LoginController::class, 'logout'])->name('logout');

        // 生徒
        Route::get('students/bulk', [Admin\StudentController::class, 'bulkCreate'])->name('students.bulk.create');
        Route::post('students/bulk', [Admin\StudentController::class, 'bulkStore'])->name('students.bulk.store');
        Route::resource('students', Admin\StudentController::class);

        // 顔写真
        Route::get('faces', [Admin\FaceSampleController::class, 'index'])->name('faces.index');
        Route::get('faces/lookalikes', [Admin\FaceSampleController::class, 'lookalikes'])->name('faces.lookalikes');
        Route::get('students/{student}/faces', [Admin\FaceSampleController::class, 'create'])->name('faces.create');
        Route::post('students/{student}/faces', [Admin\FaceSampleController::class, 'store'])->name('faces.store');
        Route::get('face-samples/{faceSample}/image', [Admin\FaceSampleController::class, 'image'])->name('faces.image');
        Route::delete('face-samples/{faceSample}', [Admin\FaceSampleController::class, 'destroy'])->name('faces.destroy');

        // クラス・授業・教室・教師・学科
        Route::resource('classes', Admin\SchoolClassController::class)->parameters(['classes' => 'schoolClass']);
        Route::resource('subjects', Admin\SubjectController::class);
        Route::resource('rooms', Admin\ClassroomController::class);
        Route::resource('teachers', Admin\TeacherController::class);
        Route::resource('departments', Admin\DepartmentController::class);  // 修業年限は、年度更新の卒業の判定に使う
        Route::resource('cameras', Admin\CameraController::class);

        // 時間割（祝日は自動。休校・振替・変則授業はここで登録する）
        Route::get('schedules', [Admin\ScheduleController::class, 'index'])->name('schedules.index');
        Route::get('schedules/create', [Admin\ScheduleController::class, 'create'])->name('schedules.create');
        Route::post('schedule/days', [Admin\ScheduleController::class, 'storeDay'])->name('schedules.days.store');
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
        Route::post('years', [Admin\AcademicYearController::class, 'store'])->name('years.store');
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
    Route::middleware(['auth:teacher', EnsureTeacherCanLogin::class])->group(function () {
        Route::get('/', [Teacher\DashboardController::class, 'index'])->name('dashboard');
        Route::post('logout', [Teacher\LoginController::class, 'logout'])->name('logout');

        // 担当授業：詳細・出席一覧と、表からの出欠の変更
        Route::resource('subjects', Teacher\SubjectController::class)->only(['show']); // Teacher\ を付ける。index メソッドはまだないので show だけ
        Route::get('subjects/{subject}/attendance', [Teacher\AttendanceController::class, 'attendance'])->name('subjects.attendance');
        Route::put('subjects/{subject}/attendance', [Teacher\AttendanceController::class, 'update'])->name('subjects.attendance.update');

        // 出席受付（入校証をかざす → 顔認証）
        Route::get('subjects/{subject}/checkin', [Teacher\CheckinController::class, 'show'])->name('checkin.show');
        Route::post('subjects/{subject}/checkin/card', [Teacher\CheckinController::class, 'card'])
            ->name('checkin.card')
            ->middleware('throttle:checkin');
        Route::post('subjects/{subject}/checkin', [Teacher\CheckinController::class, 'store'])
            ->name('checkin.store')
            ->middleware('throttle:checkin');

        // 受け持ちクラスの出席状況
        Route::get('classes', [Teacher\ClassController::class, 'index'])->name('classes.index');
        Route::get('classes/{schoolClass}', [Teacher\ClassController::class, 'show'])->name('classes.show');
        Route::put('classes/{schoolClass}/attendance', [Teacher\ClassController::class, 'update'])->name('classes.attendance.update'); // 担任による出欠の変更

        // 設定（パスワードの変更）
        Route::get('settings', [Teacher\SettingController::class, 'index'])->name('settings.index');
        Route::get('settings/password', [Teacher\SettingController::class, 'editPassword'])->name('settings.password.edit');
        Route::put('settings/password', [Teacher\SettingController::class, 'updatePassword'])
            ->name('settings.password.update')
            ->middleware('throttle:password'); // 今のパスワードを総当たりで試されないように、1分に5回まで

        // 分析
        Route::get('analyses', [Teacher\AnalysisController::class, 'index'])->name('analyses.index');
        Route::get('analyses/class/{class}', [Teacher\AnalysisController::class, 'showClass'])->name('analyses.class');
        Route::get('analyses/student/{student}', [Teacher\AnalysisController::class, 'showStudent'])->name('analyses.student');
        Route::get('analyses/subject/{subject}', [Teacher\AnalysisController::class, 'showSubject'])->name('analyses.subject');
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
    Route::middleware(['auth:camera', EnsureCameraCanLogin::class])->group(function () {
        // 出席受付（どの授業の受付かは、時刻と教室で自動で決まる）
        Route::get('/', [Camera\MatchController::class, 'index'])->name('match');
        Route::get('lessons', [Camera\MatchController::class, 'lessons'])->name('lessons'); // 画面の上の「いまの授業」
        Route::post('checkin/card', [Camera\MatchController::class, 'card'])
            ->name('checkin.card')
            ->middleware('throttle:camera-checkin');
        Route::post('checkin', [Camera\MatchController::class, 'store'])
            ->name('checkin.store')
            ->middleware('throttle:camera-checkin');
        // 受付の一時停止・方法の切り替えと、ログアウトは、パスワードがいる（間違えた回数は CameraUnlock が数える）
        Route::post('mode', [Camera\MatchController::class, 'mode'])->name('mode');
        Route::post('logout', [Camera\LoginController::class, 'logout'])->name('logout');
    });
});