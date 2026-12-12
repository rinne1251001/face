<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Camera\MatchController as CameraMatchController;
use App\Models\CardRead;
use App\Models\CheckinChallenge;
use App\Models\CheckinEmbedding;
use App\Models\FaceSample;
use App\Models\MatchLog;
use App\Services\Auth\LoginAttempts;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\ClassroomLessonCache;
use App\Services\Checkin\SubjectLessonCache;
use App\Services\ClassroomLessons;
use App\Services\Face\FaceImageStore;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceIndexVersion;
use App\Services\Face\FaceLookalikes;
use App\Services\Face\ReplayGuard;
use App\Services\Retention\RecordPruner;
use App\Services\Retention\RecordPruning;
use App\Services\SchoolCalendar;
use App\Services\SubjectClassMap;
use App\Services\TimetableVersion;
use App\Support\LockedCache;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 下の bind は、設定（config）を読んで作るだけの軽いもの。使うたびに作り直す
        // （テストで config を変えたり Storage::fake() にしたりしても、その値で動くように。Octane でも前のリクエストの設定が残らない）

        // 1回のリクエストの中では同じ SchoolCalendar を使う（同じ日付を何度も調べないように）
        $this->app->scoped(SchoolCalendar::class);

        // 照合の索引は、各サーバーの file キャッシュに置く（config/face.php の index）
        //   キーに DB の版番号が入っているので、サーバーごとに別々でも古い索引は使われない
        //   （複数台で作り直しを1回にまとめたいなら redis）
        //   復号済みの平均ベクトルは、APCu かプロセスのメモリにも置く（照合のたびにファイルを読んで復号しない）
        $this->app->singleton(FaceIndex::class, fn (Application $app): FaceIndex => new FaceIndex(
            Cache::store('file'),
            $app->make(Encrypter::class), // 平均ベクトルは暗号化してから file キャッシュに置く
            $app->make(FaceIndexVersion::class),
            config()->string('face.model_version'),
            config()->float('face.threshold'),
            config()->float('face.margin'),
            identifyCandidates: config()->integer('face.index.identify_candidates', 5),
            displayCandidates: config()->integer('face.index.display_candidates', 3),
            buildLockSeconds: config()->integer('face.index.build_lock_seconds', 60),
            buildWaitSeconds: config()->integer('face.index.build_wait_seconds', 15),
            memory: config()->string('face.index.memory', 'auto'),
            memoryTtlSeconds: config()->integer('face.index.memory_ttl_seconds', 3600),
            rosterMemoryTtlSeconds: config()->integer('face.index.roster_memory_ttl_seconds', 1800),
            rosterMemoryMaxSamples: config()->integer('face.index.roster_memory_max_samples', 2000),
        ));

        // 照合の索引の版：照合のたびに DB に聞かないように、数秒だけ APCu とプロセスのメモリに置く（config/face.php の index）
        $this->app->bind(FaceIndexVersion::class, fn (): FaceIndexVersion => new FaceIndexVersion(
            max(0, config()->integer('face.index.version_cache_seconds', 5)),
        ));

        // 顔が似ている生徒どうしの紐づけ（config/face.php の lookalike）
        //   計算し直したときの平均ベクトルの控えは、全校の索引と同じく file キャッシュに暗号化して置く
        $this->app->bind(FaceLookalikes::class, fn (Application $app): FaceLookalikes => new FaceLookalikes(
            $app->make(FaceIndex::class),
            $app->make(FaceIndexVersion::class),
            Cache::store('file'),
            $app->make(Encrypter::class),
            config()->string('face.model_version'),
            min(config()->float('face.lookalike.similarity', 0.68), config()->float('face.threshold')),
            config()->float('face.lookalike.full_rebuild_ratio', 0.3),
            max(60, config()->integer('face.lookalike.lock_seconds', 600)),
        ));

        // 特徴量の使い回しの検知（config/face.php の replay）
        //   fingerprintKey … 特徴量の HMAC の鍵（APP_KEY から作る。特徴量そのものを索引に置かないように）
        $this->app->bind(ReplayGuard::class, fn (): ReplayGuard => new ReplayGuard(
            config()->boolean('face.replay.enabled', true),
            config()->float('face.replay.similarity', 0.995),
            config()->integer('face.replay.window_days', 30),
            config()->integer('face.replay.max_compare', 20),
            config()->string('face.model_version'),
            hash_hmac('sha256', 'checkin-embedding-fingerprint', (string) config('app.key')),
        ));

        // 顔写真のファイル（config/face.php の images）。フォルダ名の鍵は APP_KEY
        $this->app->bind(FaceImageStore::class, fn (Application $app): FaceImageStore => new FaceImageStore(
            Storage::disk('local'),
            $app->make(Encrypter::class),
            config()->string('face.images.directory', 'faces'),
            (string) config('app.key'),
            config()->integer('face.images.max_pixels', 1920 * 1920),
            config()->integer('face.images.jpeg_quality', 90),
        ));

        // 受付ごとの使い捨ての値と、求める動作（config/school.php の checkin.challenge）
        $this->app->bind(ChallengeIssuer::class, function (): ChallengeIssuer {
            /** @var list<string> $actions */
            $actions = array_values(array_filter((array) config('school.checkin.challenge.actions', []), 'is_string'));

            return new ChallengeIssuer(
                config()->boolean('school.checkin.challenge.enabled', true),
                config()->integer('school.checkin.challenge.ttl_seconds', 3 * 3600),
                max(1, config()->integer('school.checkin.challenge.batch', 20)),
                $actions,
                config()->integer('school.checkin.max_client_lag_seconds', 120),
                max(1, config()->integer('school.checkin.challenge.pool_size', 60)),
                max(1, config()->integer('school.checkin.challenge.max_unused', 120)),
            );
        });

        // 教室のカメラの受付：これより遅れて届いた受付は「端末にためておいた受付」（一時停止中でも断らない）
        $this->app->when(CameraMatchController::class)
            ->needs('$queuedAfterSeconds')
            ->giveConfig('school.checkin.queued_after_seconds', 30);
        // 教室のカメラ：この秒数のうちに受付が始まる授業の照合の候補も、先に用意しておく（config/face.php の index）
        $this->app->when(CameraMatchController::class)
            ->needs('$warmAheadSeconds')
            ->giveConfig('face.index.warm_ahead_seconds', 600);

        // ロック付きの remember（同じキーを同時に作り直すのは1つのリクエストだけ。config/school.php の cache）
        $this->app->bind(LockedCache::class, fn (Application $app): LockedCache => new LockedCache(
            $app->make('cache.store'),
            config()->integer('school.cache.build_lock_seconds', 10),
            config()->integer('school.cache.build_wait_seconds', 5),
        ));

        // 教室ごと・授業ごとの「その日の授業」のキャッシュ（有効期限は config/school.php の cache）
        $this->app->bind(ClassroomLessonCache::class, fn (Application $app): ClassroomLessonCache => new ClassroomLessonCache(
            $app->make(LockedCache::class),
            $app->make(ClassroomLessons::class),
            $app->make(TimetableVersion::class),
            config()->integer('school.cache.room_lessons_ttl_seconds', 60),
        ));
        $this->app->bind(SubjectLessonCache::class, fn (Application $app): SubjectLessonCache => new SubjectLessonCache(
            $app->make(LockedCache::class),
            $app->make(TimetableVersion::class),
            $app->make(SubjectClassMap::class),
            config()->integer('school.cache.subject_lessons_ttl_seconds', 60),
        ));

        // 保持期間を過ぎた記録を消す（config/school.php の retention）
        //   消す対象：prunable() を持つモデル（使い捨ての値・送られた特徴量を先に、顔写真は最後。顔写真は照合の版を上げるため）
        $this->app->bind(RecordPruner::class, fn (): RecordPruner => new RecordPruner(
            [CheckinChallenge::class, CheckinEmbedding::class, CardRead::class, MatchLog::class, FaceSample::class],
            max(1, config()->integer('school.retention.prune.chunk', 500)),
        ));
        $this->app->bind(RecordPruning::class, function (Application $app): RecordPruning {
            /** @var array{0: int, 1: int} $lottery */
            $lottery = array_map('intval', array_values((array) config('school.retention.prune.lottery', [1, 20]))) + [1, 20];
            /** @var array<string, float> $budgets */
            $budgets = array_map('floatval', (array) config('school.retention.prune.budget_seconds', []));

            return new RecordPruning(
                $app->make('cache.store'),
                config()->string('school.retention.prune.mode', 'after_response'),
                config()->string('school.retention.prune.run_after', '16:40'),
                $lottery,
                $budgets,
            );
        });

        // パスワードの間違いの回数（ログインIDごと・guard ごと。config/school.php の password_attempts）
        $this->app->bind(LoginAttempts::class, function (Application $app): LoginAttempts {
            $limits = [];
            foreach (['teacher', 'admin', 'camera'] as $guard) {
                $limits[$guard] = [
                    'max' => max(1, config()->integer("school.password_attempts.{$guard}.max", 10)),
                    'decay_seconds' => max(1, config()->integer("school.password_attempts.{$guard}.decay_seconds", 900)),
                ];
            }

            return new LoginAttempts($app->make(CacheRateLimiter::class), $limits);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 回数制限（ルートの ->middleware('throttle:名前') で使う）
        // 名前ごとに別々に数えるので、ほかの画面の回数や、ほかの人のログインの回数とは混ざらない
        // 1分あたりの回数は config/school.php の rate_limits

        // ログイン：「ログインID ＋ パソコン（IP）」ごと（管理者・教師・カメラで共通）
        //   これとは別に、ログインIDごとにも数える（App\Services\Auth\LoginAttempts。接続元を替えて試し続けられないように）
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