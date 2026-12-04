<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Checkin\CheckinTime;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceIndexVersion;
use App\Services\SchoolCalendar;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 1回のリクエストの中では同じ SchoolCalendar を使う（同じ日付を何度も調べないように）
        $this->app->scoped(SchoolCalendar::class);

        // 端末の captured_at を信じる範囲（config/school.php の checkin）
        $this->app->singleton(CheckinTime::class, fn (): CheckinTime => new CheckinTime(
            config()->integer('school.checkin.max_client_lag_seconds', 120),
            config()->integer('school.checkin.max_client_lead_seconds', 5),
        ));

        // 照合の索引（文書 4-6）。App\Services\Face\ の FaceIndex・FaceIndexVersion・MatchResult を作ってから使う
        //   キャッシュは既定のストア（.env の CACHE_STORE）。サーバーを複数台にするときは、全台で共有できるストア（redis・database）にする
        $this->app->singleton(FaceIndex::class, fn (Application $app): FaceIndex => new FaceIndex(
            Cache::store(),
            $app->make(FaceIndexVersion::class),
            config()->string('face.model_version'),
            config()->float('face.threshold'),
            config()->float('face.margin'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 回数制限（ルートの ->middleware('throttle:名前') で使う）
        // 名前ごとに別々に数えるので、ほかの画面の回数や、ほかの人のログインの回数とは混ざらない

        // ログイン：「ログインID ＋ パソコン（IP）」ごとに1分に5回まで（管理者・教師で共通）
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(mb_strtolower((string) $request->input('login_id')).'|'.$request->ip()));

        // パスワード変更：教師ごとに1分に5回まで（今のパスワードを総当たりで試されないように）
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(5)
            ->by('teacher:'.$request->user('teacher')?->getAuthIdentifier()));

        // 顔認証の受付：教師ごとに1分に120回まで
        RateLimiter::for('checkin', fn (Request $request) => Limit::perMinute(120)
            ->by('teacher:'.$request->user('teacher')?->getAuthIdentifier()));

        // 教室のカメラの受付：カメラごとに1分に120回まで
        RateLimiter::for('camera-checkin', fn (Request $request) => Limit::perMinute(120)
            ->by('camera:'.$request->user('camera')?->getAuthIdentifier()));

        // 照合テスト：管理者ごとに1分に60回まで
        RateLimiter::for('face-match', fn (Request $request) => Limit::perMinute(60)
            ->by('admin:'.$request->user('admin')?->getAuthIdentifier()));

        // 入校証の照合・登録（読み取り・生徒の検索・登録の合計）：管理者ごとに1分に120回まで
        RateLimiter::for('card-match', fn (Request $request) => Limit::perMinute(120)
            ->by('admin:'.$request->user('admin')?->getAuthIdentifier()));
    }
}