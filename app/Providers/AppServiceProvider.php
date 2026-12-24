<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Camera\MatchController as CameraMatchController;
use App\Logging\RedactingLogManager;
use App\Models\CardRead;
use App\Models\CheckinChallenge;
use App\Models\CheckinEmbedding;
use App\Models\FaceSample;
use App\Models\MatchLog;
use App\Models\RemoteLink;
use App\Services\Auth\KnownDevices;
use App\Services\Auth\LoginAttempts;
use App\Services\CameraUnlock;
use App\Services\Checkin\ChallengeIssuer;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinTime;
use App\Services\Checkin\ClassroomLessonCache;
use App\Services\Checkin\KnownStudentBrowser;
use App\Services\Checkin\QueuedCheckin;
use App\Services\Checkin\RemoteLimitRelief;
use App\Services\Checkin\SubjectLessonCache;
use App\Services\ClassHours;
use App\Services\ClassroomLessons;
use App\Services\Face\EmbeddingShape;
use App\Services\Face\FaceDataEncrypter;
use App\Services\Face\FaceImageStore;
use App\Services\Face\FaceIndex;
use App\Services\Face\FaceIndexVersion;
use App\Services\Face\FaceLookalikes;
use App\Services\Face\FaceMemory;
use App\Services\Face\MatchLogStats;
use App\Services\Face\ReplayGuard;
use App\Services\LessonRoster;
use App\Services\Retention\ExpiredCache;
use App\Services\Retention\OrphanFaceImages;
use App\Services\Retention\RecordPruner;
use App\Services\Retention\RecordPruning;
use App\Services\SchoolCalendar;
use App\Services\SchoolPeriods;
use App\Services\SubjectClassMap;
use App\Services\TimetableVersion;
use App\Support\LockedCache;
use App\Support\SystemClock;
use Illuminate\Cache\CacheManager;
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
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 下の bind は、設定（config）を読んで作るだけの軽いもの。使うたびに作り直す
        // （テストで config を変えたり Storage::fake() にしたりしても、その値で動くように。Octane でも前のリクエストの設定が残らない）

        // ログ。チャンネルを作れなかったときの代わりのログでも、IDm などを伏せて書く（ふだんのチャンネルは config/logging.php の tap）
        $this->app->singleton('log', fn (Application $app): RedactingLogManager => new RedactingLogManager($app));

        // 1回のリクエストの中では同じ SchoolCalendar を使う（同じ日付を何度も調べないように）
        $this->app->scoped(SchoolCalendar::class);
        // 時間割と名簿の版も、1回のリクエストの中では1回だけ読む（受付のたびに、キャッシュのキーのために何度も SQL を出さないように）
        $this->app->scoped(TimetableVersion::class);

        // いまの時刻（PSR-20 の時計。CarbonImmutable::now() を返すので、テストの Carbon::setTestNow() が効く）
        $this->app->singleton(ClockInterface::class, SystemClock::class);

        // 時限の時刻と受付の開始（config/school.php の periods・checkin.opens_before）。CheckinWindow::for() が使う
        $this->app->bind(SchoolPeriods::class, fn (): SchoolPeriods => SchoolPeriods::fromConfig());

        // 授業の時間帯（1限の受付開始〜retention.prune.run_after）。受付と重なる時間帯に、重い処理を動かさないために使う
        //   （保持期間を過ぎた記録の削除・照合の索引とそっくりさんの紐づけの作り直し）
        $this->app->bind(ClassHours::class, fn (Application $app): ClassHours => ClassHours::fromConfig($app->make(SchoolPeriods::class)));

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
        //   中身に DB の版番号が入っているので、サーバーごとに別々でも古い索引は使われない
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
            $app->make(ClassHours::class), // 授業の時間帯は、返事のあとでも作り直さない（after_response のとき）
            $app->make(ClockInterface::class),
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
            $app->make(ClassHours::class), // 受付の通信のあとからは、授業の時間帯は計算しない（refreshAfterCheckin()）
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
            $app->make(ClockInterface::class), // いまの時刻（比べる過去の送信の範囲。受付の CheckinTime と同じ時計）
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
        // 受付の回数制限：これより遅れて届いた受付は、送り直しの枠で数える（上と同じ秒数）
        $this->app->when(QueuedCheckin::class)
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
            config()->integer('school.cache.room_lessons_ttl_seconds', 86400),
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
        $this->app->bind(RecordPruner::class, fn (Application $app): RecordPruner => new RecordPruner(
            [CheckinChallenge::class, CheckinEmbedding::class, CardRead::class, MatchLog::class, FaceSample::class],
            max(1, config()->integer('school.retention.prune.chunk', 500)),
            $app->make(MatchLogStats::class),
            $app->make(ClockInterface::class),
            config()->integer('school.retention.match_logs_days', 365),
            $app->make(OrphanFaceImages::class),
            $app->make(ExpiredCache::class),
        ));
        // 期限が切れたキャッシュ：ふだんのキャッシュ・回数制限の置き場所と、照合の索引を置く file（FaceIndex・FaceLookalikes）
        $this->app->bind(ExpiredCache::class, fn (Application $app): ExpiredCache => new ExpiredCache(
            $app->make(CacheManager::class),
            $app->make(ClockInterface::class),
            array_values(array_filter(['file', config('cache.default'), config('cache.limiter')], static fn (mixed $name): bool => is_string($name) && $name !== '')),
            max(1, config()->integer('school.retention.prune.chunk', 500)),
        ));

        // 照合ログの日ごとの集計（しきい値は config/face.php。変えると、最初から集計し直す）
        $this->app->bind(MatchLogStats::class, fn (Application $app): MatchLogStats => new MatchLogStats(
            $app->make(ClockInterface::class),
            config()->float('face.threshold'),
            config()->float('face.margin'),
        ));
        $this->app->bind(RecordPruning::class, function (Application $app): RecordPruning {
            /** @var array{0: int, 1: int} $lottery */
            $lottery = array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, array_values((array) config('school.retention.prune.lottery', [1, 20]))) + [1, 20];
            /** @var array<string, float> $budgets */
            $budgets = array_map(static fn (mixed $v): float => is_numeric($v) ? (float) $v : 0.0, (array) config('school.retention.prune.budget_seconds', []));

            return new RecordPruning(
                $app->make('cache.store'),
                config()->string('school.retention.prune.mode', 'after_response'),
                config()->string('school.retention.prune.run_after', '16:40'),
                $lottery,
                $budgets,
                $app->make(ClassHours::class), // 授業の時間帯（1限の受付開始〜run_after）は消さない
                $app->make(ClockInterface::class), // いまの時刻（受付の CheckinTime と同じ時計）
            );
        });

        // パスワードの間違いの回数（guard ごと。config/school.php の password_attempts）
        //   max … ログインID＋接続元ごと、max_per_id … ログインIDごと（max より少なくはしない）
        //   kiosk … 教室のカメラの画面のパスワード確認（CameraUnlock）。ログイン画面とは別に数える
        $this->app->bind(LoginAttempts::class, function (Application $app): LoginAttempts {
            $limits = [];
            foreach (['teacher', 'admin', 'camera', 'kiosk'] as $guard) {
                $max = max(1, config()->integer("school.password_attempts.{$guard}.max", 10));
                $limits[$guard] = [
                    'max' => $max,
                    'max_per_id' => max($max, config()->integer("school.password_attempts.{$guard}.max_per_id", 50)),
                    'decay_seconds' => max(1, config()->integer("school.password_attempts.{$guard}.decay_seconds", 900)),
                ];
            }

            return new LoginAttempts($app->make(CacheRateLimiter::class), $limits);
        });

        // ログインしたことがある端末（クッキー。config/school.php の known_devices）。パスワードの間違いと throttle:login を、別の枠で数える
        $this->app->bind(KnownDevices::class, fn (Application $app): KnownDevices => new KnownDevices(
            $app->make('cookie'),
            max(1, config()->integer('school.known_devices.days', 180)),
        ));

        // 出席URLの回数制限を、管理者がしばらくの間だけ緩める（config/school.php の remote_limit_relief）
        //   回数制限を数えるのと同じキャッシュに置く（config/cache.php の limiter。空なら、ふだんのキャッシュ）
        $this->app->bind(RemoteLimitRelief::class, function (Application $app): RemoteLimitRelief {
            $limiter = config('cache.limiter');

            return new RemoteLimitRelief(
                $app->make(CacheManager::class)->store(is_string($limiter) && $limiter !== '' ? $limiter : null),
                $app->make(ClockInterface::class),
                max(1, config()->integer('school.remote_limit_relief.minutes', 10)),
                max(1, config()->integer('school.remote_limit_relief.multiplier', 5)),
            );
        });

        // 教室のカメラの画面のパスワード確認：カメラごと・IP ごとの間違いの回数（config/school.php の camera_unlock）
        $this->app->bind(CameraUnlock::class, fn (Application $app): CameraUnlock => new CameraUnlock(
            $app->make(LoginAttempts::class),
            $app->make(KnownDevices::class),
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

        // ログイン：「ログインID ＋ パソコン（IP）」ごとと、パソコン（IP）ごと（管理者・教師・カメラで共通）
        //   IP ごとの枠：ログインIDを替えながら送られても止める（ログインIDごとの枠だけだと、IDを替えれば何回でも送れて、
        //   そのたびにパスワードのハッシュの計算（bcrypt）でワーカーがふさがる。よくあるパスワード1つを、大勢のIDで試すこともできる）
        //   始業前は、大勢の先生と教室のカメラが、学校の同じ IP からログインするので、大きめにする
        //   そのログインIDでログインしたことがある端末（KnownDevices）は、2つの枠の代わりに、端末ごとに数える
        //     学校の中では、みんなが同じ IP になることがあり、だれかが送り続けると、2つの枠で全員がログインできなくなるため
        //   これとは別に、パスワードの間違いを、ログインID＋接続元ごと・ログインIDごとにも数える（App\Services\Auth\LoginAttempts）
        RateLimiter::for('login', function (Request $request): array {
            $loginId = $request->string('login_id')->toString();
            $device = $this->app->make(KnownDevices::class)->find($request, (string) $request->segment(1), $loginId); // URL の先頭（admin・teacher・camera）がガードの名前
            if ($device !== null) {
                return [Limit::perMinute(self::perMinute('login'))->by('login-device:'.$device)];
            }

            return [
                Limit::perMinute(self::perMinute('login'))->by('login:'.mb_strtolower($loginId).'|'.$request->ip()),
                Limit::perMinute(self::perMinute('login_ip'))->by('login-ip:'.$request->ip()),
            ];
        });

        // パスワード変更：教師ごと（今のパスワードを総当たりで試されないように）
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(self::perMinute('password'))
            ->by('teacher:'.self::userKey('teacher')));

        // 顔認証の受付：教師ごと
        //   端末にためておいた受付の送り直しは、受付の場の送信とは別に数える。2つの枠とは別に、合計の枠でも数える（checkinLimits()）
        RateLimiter::for('checkin', fn (Request $request): array => $this->checkinLimits(
            $request,
            'checkin',
            'teacher',
            $request->user('teacher')?->getAuthIdentifier(),
        ));

        // 教室のカメラの受付：カメラごと（数え方は、先生の受付と同じ）
        RateLimiter::for('camera-checkin', fn (Request $request): array => $this->checkinLimits(
            $request,
            'camera_checkin',
            'camera',
            $request->user('camera')?->getAuthIdentifier(),
        ));

        // 教室のカメラの「いまの授業」の読み直し：カメラごと（読み直しのたびに、照合の準備の後処理が動くため）
        RateLimiter::for('camera-lessons', fn (Request $request) => Limit::perMinute(self::perMinute('camera_lessons'))
            ->by('camera-lessons:'.self::userKey('camera')));

        // 照合テスト：管理者ごと
        RateLimiter::for('face-match', fn (Request $request) => Limit::perMinute(self::perMinute('face_match'))
            ->by('admin:'.self::userKey('admin')));

        // 入校証の照合・登録（読み取り・生徒の検索・登録の合計）：管理者ごと
        RateLimiter::for('card-match', fn (Request $request) => Limit::perMinute(self::perMinute('card_match'))
            ->by('admin:'.self::userKey('admin')));

        // 出席URLの学籍番号とキーワード（だれでも送れる）：学籍番号＋接続元ごと・ブラウザ（セッション）ごと・出席URL＋接続元ごと
        //   教室では、生徒みんなが学校の同じ接続元（IP）から送る。接続元だけで数えると、同じ時間に出席URLを使うほかの授業の分まで
        //   同じ枠で数えて、関係のない授業の受付まで止まるので、出席URLごとに分けて数える
        //   ブラウザごとの枠：1台の端末が、授業全体の枠を使い切らないようにする（セッションを作り直しても、出席URLの枠は残る）
        //     先に、すべての枠を確かめてから数える（ThrottleRequests）ので、ブラウザごとの枠で止まった分は、授業の枠には数えない
        //   学籍番号だけでは数えない（ほかの人が、その学籍番号で間違いを送り続けて、本人を締め出せてしまうため）
        //   キーワードは出席URLに1つで、生徒ごとの秘密ではないので、学籍番号ごとに数えても総当たりは防げない。
        //   総当たりを止めるのは、出席URL＋接続元ごとの枠。生徒ごとの本人確認は、そのあとの顔認証（throttle:remote-checkin）
        //   出席URLだけ（接続元なし）では数えない（URL を知っている人が外から送り続けて、教室の全員を締め出せてしまうため）
        //   わざと送り続けられて、授業の枠を使い切られたときは、管理者がしばらくの間だけ緩められる（remoteLinkLimit()）
        //   学籍番号は、入れられたとおりではなく、全角・半角と大文字・小文字をそろえて数える（書き方を変えて枠を増やされないように）
        //   その学籍番号で出席したことがあるブラウザ（KnownStudentBrowser）は、接続元で数える2つの枠の代わりに、学籍番号ごとに数える
        //     （同じ回線のだれかに、接続元の枠を使い切られても止まらない。はじめてのブラウザは、上の3つの枠で数える）
        RateLimiter::for('remote-identify', function (Request $request): array {
            $studentNumber = $request->string('student_number')->toString();
            $session = Limit::perMinute(self::perMinute('remote_identify_session'))->by('remote-identify-session:'.$request->session()->getId());

            $known = $this->app->make(KnownStudentBrowser::class)->identifying($request, $studentNumber);
            if ($known !== null) {
                return [Limit::perMinute(self::perMinute('remote_identify'))->by('remote-identify-known:'.$known), $session];
            }

            return [
                Limit::perMinute(self::perMinute('remote_identify'))->by('remote-identify:'.KnownStudentBrowser::normalize($studentNumber).'|'.$request->ip()),
                $session,
                $this->remoteLinkLimit($request, 'remote_identify_link'),
            ];
        });

        // 出席URLの顔認証：ブラウザ（セッション）ごと・出席URL＋接続元ごと（分け方の理由は、上の remote-identify と同じ）
        //   出席したことがあるブラウザは、出席URL＋接続元ごとの代わりに、学籍番号ごとに数える
        RateLimiter::for('remote-checkin', function (Request $request): array {
            $session = Limit::perMinute(self::perMinute('remote_checkin_session'))->by('remote-checkin-session:'.$request->session()->getId());

            $known = $this->app->make(KnownStudentBrowser::class)->checkingIn($request, self::remoteLinkToken($request));
            if ($known !== null) {
                return [$session, Limit::perMinute(self::perMinute('remote_checkin_session'))->by('remote-checkin-known:'.$known)];
            }

            return [$session, $this->remoteLinkLimit($request, 'remote_checkin_link')];
        });

        // CSP の違反の知らせ（だれでも送れる）：接続元ごと（ログをあふれさせないように）
        RateLimiter::for('csp-report', fn (Request $request) => Limit::perMinute(self::perMinute('csp_report'))
            ->by('csp-report:'.$request->ip()));
    }

    /**
     * 出席URL＋接続元ごとの枠
     *   管理者が緩めている間（RemoteLimitRelief）は、別のキーで数え直して、上限を multiplier 倍にする
     *
     * @param  'remote_identify_link'|'remote_checkin_link'  $name
     */
    private function remoteLinkLimit(Request $request, string $name): Limit
    {
        $token = self::remoteLinkKey($request);
        $relief = $this->app->make(RemoteLimitRelief::class);
        $reliefId = $relief->activeId($token);

        return $reliefId === null
            ? Limit::perMinute(self::perMinute($name))->by("{$name}:{$token}|{$request->ip()}")
            : Limit::perMinute(self::perMinute($name) * $relief->multiplier())->by("{$name}:{$token}|{$request->ip()}|{$reliefId}");
    }

    /**
     * どの出席URLか（回数制限のキー）
     *   ・データベースにある出席URLの乱数（token）を使う。送られてきた文字列は使わない
     *     MySQL・MariaDB は大文字・小文字を区別せずに探すので、文字列のままだと、書き方を変えるだけで枠を増やせてしまう
     *   ・ない出席URLは、全部まとめて1つの枠にする（でたらめな URL に替えながら送られても、接続元ごとに止まる。ある出席URLの枠には影響しない）
     */
    private static function remoteLinkKey(Request $request): string
    {
        $token = RemoteLink::query()->where('token', self::remoteLinkToken($request))->value('token'); // 一意の索引で探す

        return is_string($token) ? $token : 'unknown'; // 乱数は40文字なので、重ならない
    }

    // URL に付いている出席URLの乱数（回数制限はモデルを読み込む前に動くので、ふつうは文字列のまま）
    private static function remoteLinkToken(Request $request): string
    {
        $link = $request->route('remoteLink');

        return $link instanceof RemoteLink ? $link->token : (is_string($link) ? $link : '');
    }

    // 回数を数える単位にする、ログイン中の利用者の ID（ログインしていなければ空。ルートの auth で、ふつうはログイン済み）
    //   $request->user($guard) と同じ利用者を、ガードから読む
    private static function userKey(string $guard): string
    {
        $id = auth()->guard($guard)->id();

        return is_int($id) || is_string($id) ? (string) $id : '';
    }

    // config/school.php の rate_limits の回数（1分あたり）
    private static function perMinute(string $name): int
    {
        return config()->integer("school.rate_limits.{$name}");
    }

    /**
     * 受付の回数制限（先生の受付・教室のカメラの受付）
     *   ・受付の場の送信（rate_limits.{$name}）と、端末にためておいた受付の送り直し（rate_limits.{$name}_queued）は別に数える
     *     回線が戻った直後に、たまっていた分の送り直しで、受付の場の回数を使い切らないように
     *     送り直しかは、かざした・写した時刻（captured_at）から届くまでの遅れで決める（QueuedCheckin）
     *   ・2つとは別に、合計（rate_limits.{$name}_total）でも数える
     *     captured_at も端末の申告なので、遅れたふりをしても、合計より多くは送れないように
     *   どれか1つでも超えたら 429（Retry-After 付き）
     *
     * @param  'checkin'|'camera_checkin'  $name
     * @return list<Limit>
     */
    private function checkinLimits(Request $request, string $name, string $who, mixed $id): array
    {
        $owner = $who.':'.(is_scalar($id) ? (string) $id : '');
        $queued = $this->app->make(QueuedCheckin::class)->claimedBy($request);

        return [
            $queued
                ? Limit::perMinute(self::perMinute("{$name}_queued"))->by("{$owner}:queued")
                : Limit::perMinute(self::perMinute($name))->by($owner),
            Limit::perMinute(self::perMinute("{$name}_total"))->by("{$owner}:total"),
        ];
    }
}
