<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Face\FaceIndex;
use App\Services\Face\FaceIndexVersion;
use App\Services\SchoolCalendar;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Encryption\Encrypter;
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

        // 照合の索引は、各サーバーの file キャッシュに置く
        //   キーに DB の版番号が入っているので、サーバーごとに別々でも古い索引は使われない
        //   （複数台で作り直しを1回にまとめたいなら redis）
        $this->app->singleton(FaceIndex::class, fn (Application $app): FaceIndex => new FaceIndex(
            Cache::store('file'),
            $app->make(Encrypter::class), // 平均ベクトルは暗号化してから file キャッシュに置く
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
        // 1分あたりの回数は config/school.php の rate_limits

        // ログイン：「ログインID ＋ パソコン（IP）」ごと（管理者・教師で共通）
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(self::perMinute('login'))
            ->by(mb_strtolower((string) $request->input('login_id')).'|'.$request->ip()));

        // パスワード変更：教師ごと（今のパスワードを総当たりで試されないように）
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(self::perMinute('password'))
            ->by('teacher:'.$request->user('teacher')?->getAuthIdentifier()));

        // 顔認証の受付：教師ごと
        RateLimiter::for('checkin', fn (Request $request) => Limit::perMinute(self::perMinute('checkin'))
            ->by('teacher:'.$request->user('teacher')?->getAuthIdentifier()));

        // 教室のカメラの受付：カメラごと
        RateLimiter::for('camera-checkin', fn (Request $request) => Limit::perMinute(self::perMinute('camera_checkin'))
            ->by('camera:'.$request->user('camera')?->getAuthIdentifier()));

        // 照合テスト：管理者ごと
        RateLimiter::for('face-match', fn (Request $request) => Limit::perMinute(self::perMinute('face_match'))
            ->by('admin:'.$request->user('admin')?->getAuthIdentifier()));

        // 入校証の照合・登録（読み取り・生徒の検索・登録の合計）：管理者ごと
        RateLimiter::for('card-match', fn (Request $request) => Limit::perMinute(self::perMinute('card_match'))
            ->by('admin:'.$request->user('admin')?->getAuthIdentifier()));
    }

    // config/school.php の rate_limits の回数（1分あたり）
    private static function perMinute(string $name): int
    {
        return config()->integer("school.rate_limits.{$name}");
    }
}