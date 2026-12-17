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
use App\Services\CameraUnlock;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\ClassroomLessonCache;
use App\Services\Checkin\SubjectLessonCache;
use App\Services\ClassroomLessons;
use App\Services\LessonRoster;
use App\Services\Face\EmbeddingShape;
use App\Services\Face\FaceDataEncrypter;
use App\Services\Face\FaceImageStore;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceIndexVersion;
use App\Services\Face\FaceLookalikes;
use App\Services\Face\FaceMemory;
use App\Services\Face\ReplayGuard;
use App\Services\Retention\RecordPruner;
use App\Services\Retention\RecordPruning;
use App\Services\SchoolCalendar;
use App\Services\SchoolPeriods;
use App\Services\SubjectClassMap;
use App\Services\TimetableVersion;
use App\Support\LockedCache;
use App\Support\SystemClock;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

class AppServiceProvider extends ServiceProvider
{
    // 端末にためておいた受付を送り直すときに、端末（face-checkin.js）が付けるヘッダー
    //   受付の場での送信とは別に回数を数える（回線が戻った直後に、たまった分の送り直しで受付の回数を使い切らないように）
    public const QUEUED_HEADER = 'X-Checkin-Queued';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 下の bind は、設定（config）を読んで作るだけの軽いもの。使うたびに作り直す
        // （テストで config を変えたり Storage::fake() にしたりしても、その値で動くように。Octane でも前のリクエストの設定が残らない）

        // 1回のリクエストの中では同じ SchoolCalendar を使う（同じ日付を何度も調べないように）
        $this->app->scoped(SchoolCalendar::class);

        // いまの時刻（PSR-20 の時計。CarbonImmutable::now() を返すので、テストの Carbon::setTestNow() が効く）
        $this->app->singleton(ClockInterface::class, SystemClock::class);

        // 時限の時刻と受付の開始（config/school.php の periods・checkin.opens_before）。CheckinWindow::for() が使う
        $this->app->bind(SchoolPeriods::class, fn (): SchoolPeriods => SchoolPeriods::fromConfig());

        // 受け付ける特徴量の次元数（config/face.php の min_dimension・max_dimension）。FaceVector::normalize() が使う
        $this->app->bind(EmbeddingShape::class, fn (): EmbeddingShape => EmbeddingShape::fromConfig());

        // 打刻が起きた時刻を決める（config/school.php の checkin）
        $this->app->bind(CheckinTime::class, fn (Application $app): CheckinTime => new CheckinTime(
            config()->integer('school.checkin.max_client_lag_seconds', 120),
            config()->integer('school.checkin.max_client_lead_seconds', 5),
            config()->integer('school.checkin.max_delayed_seconds', 6 * 3600),
            $app->make(ClockInterface::class),
        ));

        // 生体データ専用の暗号化（config/face.php の encryption。FACE_DATA_KEY。空なら APP_KEY）
        //   顔の特徴量（EncryptedVector）・顔写真・照合の索引とそっくりさんの紐づけの控え・特徴量の指紋とフォルダ名の HMAC に使う
        //   1回のリクエスト（ジョブ）の中では同じものを使う（特徴量を読むたびに鍵を読み直さない）
        $this->app->scoped(FaceDataEncrypter::class, fn (): FaceDataEncrypter => FaceDataEncrypter::fromConfig());

        // 照合の索引で、リクエストをまたいで置いておく値（復号済みの特徴量と、索引の版。config/face.php の index.memory）
        //   singleton：Octane・キューのワーカーでは、同じプロセスのリクエストどうしで使い回す（以前の static プロパティの代わり）
        //   テストではアプリを作り直すたびに空になる
        $this->app->singleton(FaceMemory::class, fn (): FaceMemory => new FaceMemory(
            config()->string('face.index.memory', 'auto'),
        ));

        // 照合の索引は、各サーバーの file キャッシュに置く（config/face.php の index）
        //   キーに DB の版番号が入っているので、サーバーごとに別々でも古い索引は使われない
        //   （複数台で作り直しを1回にまとめたいなら redis）
        //   復号済みの平均ベクトルは、APCu かプロセスのメモリにも置く（FaceMemory。照合のたびにファイルを読んで復号しない）
        //   置いておく値は FaceMemory が持つので、FaceIndex そのものは使うたびに作り直してよい
        $this->app->bind(FaceIndex::class, fn (Application $app): FaceIndex => new FaceIndex(
            Cache::store('file'),
            $app->make(FaceDataEncrypter::class), // 平均ベクトルは生体データ用の鍵で暗号化してから file キャッシュに置く
            $app->make(FaceIndexVersion::class),
            $app->make(FaceMemory::class),
            config()->string('face.model_version'),
            config()->float('face.threshold'),
            config()->float('face.margin'),
            identifyCandidates: config()->integer('face.index.identify_candidates', 5),
            displayCandidates: config()->integer('face.index.display_candidates', 3),
            buildLockSeconds: config()->integer('face.index.build_lock_seconds', 60),
            buildWaitSeconds: config()->integer('face.index.build_wait_seconds', 15),
            memoryTtlSeconds: config()->integer('face.index.memory_ttl_seconds', 3600),
            rosterMemoryTtlSeconds: config()->integer('face.index.roster_memory_ttl_seconds', 1800),
            rosterMemoryMaxSamples: config()->integer('face.index.roster_memory_max_samples', 2000),
        ));

        // 照合の索引の版：照合のたびに DB に聞かないように、数秒だけ APCu とプロセスのメモリに置く（config/face.php の index）
        $this->app->bind(FaceIndexVersion::class, fn (Application $app): FaceIndexVersion => new FaceIndexVersion(
            $app->make(FaceMemory::class),
            max(0, config()->integer('face.index.version_cache_seconds', 5)),
            config()->string('face.index.rebuild', 'after_response'),
        ));

        // 顔が似ている生徒どうしの紐づけ（config/face.php の lookalike）
        //   計算し直したときの平均ベクトルの控えは、全校の索引と同じく file キャッシュに、生体データ用の鍵で暗号化して置く
        $this->app->bind(FaceLookalikes::class, fn (Application $app): FaceLookalikes => new FaceLookalikes(
            $app->make(FaceIndex::class),
            $app->make(FaceIndexVersion::class),
            Cache::store('file'),
            $app->make(FaceDataEncrypter::class),
            config()->string('face.model_version'),
            min(config()->float('face.lookalike.similarity', 0.68), config()->float('face.threshold')),
            config()->float('face.lookalike.full_rebuild_ratio', 0.3),
            max(60, config()->integer('face.lookalike.lock_seconds', 600)),
            config()->string('face.index.rebuild', 'after_response'),
        ));

        // 特徴量の使い回しの検知（config/face.php の replay）
        //   fingerprintKey … 特徴量の HMAC の鍵（生体データ用の鍵から作る。特徴量そのものを索引に置かないように）
        //                    FACE_DATA_KEY が空なら APP_KEY から作るので、以前と同じ値になる
        $this->app->bind(ReplayGuard::class, fn (Application $app): ReplayGuard => new ReplayGuard(
            config()->boolean('face.replay.enabled', true),
            config()->float('face.replay.similarity', 0.995),
            config()->integer('face.replay.window_days', 30),
            config()->integer('face.replay.max_compare', 20),
            config()->string('face.model_version'),
            $app->make(FaceDataEncrypter::class)->hmac('checkin-embedding-fingerprint'),
        ));

        // 顔写真のファイル（config/face.php の images）。中身の暗号化とフォルダ名の鍵は、生体データ用の鍵
        $this->app->bind(FaceImageStore::class, fn (Application $app): FaceImageStore => new FaceImageStore(
            Storage::disk('local'),
            $app->make(FaceDataEncrypter::class),
            config()->string('face.images.directory', 'faces'),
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

        // 受付の監査ログ（使い捨ての値で断った受付など。config/school.php の checkin.audit_log_channel）
        $this->app->bind(CheckinAudit::class, fn (): CheckinAudit => new CheckinAudit(
            Log::channel(config()->string('school.checkin.audit_log_channel', 'checkin')),
        ));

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

        // 授業ごとの「その日の受講生とクラス」と、受講の判定（有効期限は config/school.php の cache.roster_ttl_seconds）
        //   出席一覧の表・先生の受付・教室のカメラの受付（ClassroomAttendees）が、同じ判定を使う
        $this->app->bind(LessonRoster::class, fn (Application $app): LessonRoster => new LessonRoster(
            $app->make(LockedCache::class),
            $app->make(TimetableVersion::class),
            $app->make(SubjectLessonCache::class),
            config()->integer('school.cache.roster_ttl_seconds', 60),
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
                $app->make(SchoolPeriods::class), // 授業の時間帯（1限の受付開始〜run_after）は消さない
                $app->make(ClockInterface::class), // いまの時刻（受付の CheckinTime と同じ時計）
            );
        });

        // パスワードの間違いの回数（ログインIDごと・guard ごと。config/school.php の password_attempts）
        //   kiosk … 教室のカメラの画面のパスワード確認（CameraUnlock）。ログイン画面とは別に数える
        $this->app->bind(LoginAttempts::class, function (Application $app): LoginAttempts {
            $limits = [];
            foreach (['teacher', 'admin', 'camera', 'kiosk'] as $guard) {
                $limits[$guard] = [
                    'max' => max(1, config()->integer("school.password_attempts.{$guard}.max", 10)),
                    'decay_seconds' => max(1, config()->integer("school.password_attempts.{$guard}.decay_seconds", 900)),
                ];
            }

            return new LoginAttempts($app->make(CacheRateLimiter::class), $limits);
        });

        // 教室のカメラの画面のパスワード確認：カメラごと・IP ごとの間違いの回数（config/school.php の camera_unlock）
        $this->app->bind(CameraUnlock::class, fn (Application $app): CameraUnlock => new CameraUnlock(
            $app->make(LoginAttempts::class),
            max(1, config()->integer('school.camera_unlock.max_attempts', 5)),
            max(1, config()->integer('school.camera_unlock.decay_seconds', 60)),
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
        // 回数を超えたときの 429 には Retry-After（何秒後に送ればよいか）が付く。端末（face-checkin.js）はそれに合わせて送り直す

        // ログイン：「ログインID ＋ パソコン（IP）」ごと（管理者・教師・カメラで共通）
        //   これとは別に、ログインIDごとにも数える（App\Services\Auth\LoginAttempts。接続元を替えて試し続けられないように）
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(self::perMinute('login'))
            ->by(mb_strtolower((string) $request->input('login_id')).'|'.$request->ip()));

        // パスワード変更：教師ごと（今のパスワードを総当たりで試されないように）
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(self::perMinute('password'))
            ->by('teacher:'.$request->user('teacher')?->getAuthIdentifier()));

        // 顔認証の受付：教師ごと
        //   端末にためておいた受付の送り直し（QUEUED_HEADER 付き）は、受付の場の送信とは別に数える
        RateLimiter::for('checkin', fn (Request $request) => self::isQueued($request)
            ? Limit::perMinute(self::perMinute('checkin_queued'))->by('teacher-queued:'.$request->user('teacher')?->getAuthIdentifier())
            : Limit::perMinute(self::perMinute('checkin'))->by('teacher:'.$request->user('teacher')?->getAuthIdentifier()));

        // 教室のカメラの受付：カメラごと（送り直しは、先生の受付と同じく別に数える）
        RateLimiter::for('camera-checkin', fn (Request $request) => self::isQueued($request)
            ? Limit::perMinute(self::perMinute('camera_checkin_queued'))->by('camera-queued:'.$request->user('camera')?->getAuthIdentifier())
            : Limit::perMinute(self::perMinute('camera_checkin'))->by('camera:'.$request->user('camera')?->getAuthIdentifier()));

        // 教室のカメラの「いまの授業」の読み直し：カメラごと（読み直しのたびに、照合の準備の後処理が動くため）
        RateLimiter::for('camera-lessons', fn (Request $request) => Limit::perMinute(self::perMinute('camera_lessons'))
            ->by('camera-lessons:'.$request->user('camera')?->getAuthIdentifier()));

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

    // 端末にためておいた受付の送り直しか（face-checkin.js が QUEUED_HEADER: 1 を付ける）
    private static function isQueued(Request $request): bool
    {
        return $request->headers->get(self::QUEUED_HEADER) === '1';
    }
}