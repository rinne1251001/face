<?php

// 学校の時間割の設定（学校によって変わる値は、モデルではなくここにまとめる）
return [
    // 各時限の開始・終了時刻
    'periods' => [
        1 => ['start' => '09:00', 'end' => '09:50'],
        2 => ['start' => '10:00', 'end' => '10:50'],
        3 => ['start' => '11:00', 'end' => '11:50'],
        4 => ['start' => '12:40', 'end' => '13:30'],
        5 => ['start' => '13:40', 'end' => '14:30'],
        6 => ['start' => '14:40', 'end' => '15:30'],
        7 => ['start' => '15:40', 'end' => '16:30'],
    ],

    // 時間割の画面にいつも表示する時限（これより後ろの時限は、授業がある週だけ表示する）
    'always_shown_periods' => 6,

    // 顔認証の受付（出席・遅刻の判定。判定のしかたは App\Services\CheckinWindow）
    //   授業開始の opens_before 分前 〜 開始時刻 … 出席
    //   開始時刻を過ぎてから 〜 終了時刻       … 遅刻
    //   それより前・後は受け付けない。顔認証をしなかった生徒は、受付が終わった時点で欠席になる
    'checkin' => [
        'opens_before' => 30,

        // 端末から届いた「かざした・写した時刻（captured_at）」を、判定に使ってよい範囲（App\Services\Checkin\CheckinTime）
        //   max_client_lag_seconds  … 端末の時刻が、サーバーに届いた時刻より何秒前までなら、そのまま信じるか（通信の遅れ・送り直しの分）
        //   max_client_lead_seconds … 端末の時刻が、サーバーに届いた時刻より何秒先までなら信じるか（端末の時計が少し進んでいる分）
        //   max_delayed_seconds     … max_client_lag_seconds を超えて届いた送信（回線が切れていて、端末にためておいた分）を、
        //                             何秒前の分まで受け付けるか。受け付けた記録は time_source=client_delayed・needs_review=true になる
        //                             （同じ日の分だけ。これより古い送信・日付をまたいだ送信は expired で断り、受付の監査ログに残す。
        //                               届いた時刻の打刻とみなすと、朝かざした生徒が、午後の時限に出席したことになってしまうため）
        //   かざしてから届くまでの時間は、端末の captured_at と sent_at（送った時刻）の差で数える（端末の時計がずれていても正しく出る）
        //                             同じ request_id の顔認証の再送を受け付ける期間にも使う（最初の送信から。App\Actions\Checkin\MatchFace）
        //   端末の時刻（max_client_lag_seconds 以内）で判定して、サーバーに届いた時刻で判定すると出席・遅刻が変わる境目の打刻は、
        //   needs_review=true にする（App\Services\Checkin\OccurredAt::needsReviewFor()）
        'max_client_lag_seconds' => 120,
        'max_client_lead_seconds' => 5,
        'max_delayed_seconds' => 6 * 3600,

        // 端末にためておいた受付（回線が切れていた間の分）とみなす遅れ（秒）
        //   かざした・写した時刻（端末の時刻）から、これより長くたって届いた受付は、教室のカメラが一時停止中でも断らない
        //   ただし、その時刻で出席・遅刻を判定する受付だけ（前の日・max_delayed_seconds より前の打刻は、一時停止に関係なく expired で断る）
        //   受付の回数制限でも、この受付を送り直しの枠で数える（rate_limits の *_queued）
        //   （かざした・写した時点では受付中だった。授業の終わりに一時停止したあとで、まとめて届くことがある）
        //   face-checkin.js の INLINE_WINDOW（受付の場で送り直している時間。20秒）より長くする
        'queued_after_seconds' => 30,

        // 受付の1回のリクエストで、PHP が計算してよい秒数（App\Http\Middleware\LimitCheckinTime。受付の POST だけ）
        //   端末は 8 秒で待つのをやめて送り直す（face-checkin.js の REQUEST_TIMEOUT）。それより長くサーバーが計算し続けると、
        //   送り直しが積み重なって、PHP-FPM のワーカーを使い切る。超えたら 503 + Retry-After（App\Exceptions\ServerBusy）
        //   PHP のこの上限は、PHP 自身の計算の時間（顔の照合など）だけを数える。データベースの待ちは DB_LOCK_WAIT_TIMEOUT
        //   （config/database.php）で切る。待ち時間も含めた上限は、PHP-FPM の request_terminate_timeout（必ず設定する。docs/operations.md）で決める
        'time_limit_seconds' => (int) env('CHECKIN_TIME_LIMIT', 10),

        // 受付ごとにサーバーが発行する使い捨ての値（App\Services\Checkin\ChallengeIssuer）
        //   端末は回線が切れても顔認証を続けられるよう、pool_size 個までためておき、顔認証1回につき1つ使う
        //   ttl_seconds … 発行してから、この秒数のうちに撮った顔だけ受け付ける（回線が切れていても、この時間は受付を続けられる）
        //   batch       … 1回に発行する数（端末は pool_size に届くまで、何回かに分けてもらう）
        //   pool_size   … 端末にためておく数（1クラスの人数＋予備。回線が切れている間に、顔認証できる人数）
        //   max_unused  … ログインごとに、まだ使われていない値をいくつまで発行するか
        //                 （セッションを盗まれても、表をふくらませられないように。pool_size より大きくする）
        //                 ログアウトすると、そのログインの分は失効するので、ログインし直せば、また 0 から数える
        //   actions     … 顔認証のときに求める動作（face-checkin.js の ACTION_CHECKS と同じキー）
        'challenge' => [
            'enabled' => (bool) env('CHECKIN_CHALLENGE_ENABLED', true),
            'ttl_seconds' => 3 * 3600,
            'batch' => 20,
            'pool_size' => 60,
            'max_unused' => 120,
            'actions' => ['turn_left', 'turn_right', 'nod'],
            'retention_days' => 7, // 使い終わった・期限切れの値を残す日数（1日1回消す。retention.prune）
        ],

        // 遅れて届いた打刻（needs_review）を、ダッシュボードに何日前の分まで出すか
        'review_days' => 7,

        // 受付の監査ログを書くチャネル（config/logging.php の channels。CheckinAudit）
        //   使い捨ての値で断った受付など、照合ログに残らない受付を残す。'null' にすると残さない
        'audit_log_channel' => env('CHECKIN_AUDIT_LOG_CHANNEL', 'checkin'),
    ],

    // キャッシュ（App\Support\LockedCache を使う。作り直すのは1つのリクエストだけ）
    'cache' => [
        'room_lessons_ttl_seconds' => 24 * 3600, // 教室ごとの「その日の授業」（ClassroomLessonCache。全校の分を1日に1回作る。時間割・生徒のクラス・受講する授業・生徒ごとの教室を変えたら、すぐに作り直す）
        'subject_lessons_ttl_seconds' => 60, // 授業ごとの「その日の時限とクラス」（SubjectLessonCache。時間割・生徒のクラス・受講する授業を変えたら、すぐに作り直す）
        'roster_ttl_seconds' => 60,          // 授業ごとの「その日の受講生とクラス」（LessonRoster。クラス・受講する授業を変えたら、すぐに作り直す。休学の登録は、この秒数で反映）
        'build_lock_seconds' => 10,          // 作り直しのロックを持っていられる秒数
        'build_wait_seconds' => 5,           // ほかのリクエストの作り直しを待つ秒数（過ぎたら自分で作る）
    ],

    // 管理者の「入校証の照合・登録」：登録の直前、何分以内のタッチの記録にも生徒を付けるか
    'card_match' => [
        'link_recent_minutes' => 5,
    ],

    // 記録を残す日数（これより古い記録は、1日1回消す。消し方は下の prune）
    //   同じときに、データベースに行がない顔写真のファイルと、期限が切れたキャッシュも消す（App\Services\Retention の OrphanFaceImages・ExpiredCache）
    //   match_logs … 顔認証の照合ログ（出席記録からのつながりは消えるが、出席記録そのものは残る）
    //   card_reads … 入校証をタッチした記録（だれが・いつ。居場所の記録になるので短めにする）
    //   face_samples_days_after_leave … 照合の対象から外した（卒業・退学・停止）生徒の顔写真と特徴量を、外してから何日残すか
    //                                    （students.deactivated_at から数える。停止のあと戻すなら、この日数のうちに戻す。過ぎたら登録し直し）
    'retention' => [
        'match_logs_days' => 365,
        'card_reads_days' => 90,
        'face_samples_days_after_leave' => 90,

        // 古い記録を消す処理を、どう動かすか（App\Services\Retention\RecordPruning）
        //   cron で schedule:run を動かせる環境では、毎日 3:10 に records:prune が動く（routes/console.php）。
        //   動かせない環境でも消せるように、ふつうのリクエストをきっかけにして、1日1回消す（TriggerRecordPruning）。
        //   cron で消した日は、リクエストからは消さない（「最後に消し終えた日」を共有する）
        //   mode
        //     after_response … きっかけのリクエストの返事を返したあと、同じ PHP のプロセスで消す（キューのワーカーはいらない）
        //     queue          … キューのジョブにする（queue:work を常に動かせる環境向け）
        //     lazy           … きっかけのリクエストの中で、少しずつ消す（budget_seconds 秒まで。残りは次のきっかけで続ける）
        //   run_after      … この時刻を過ぎてから消す（授業中の受付と重ならないように。7限の終わりのあと）
        //                    1限の受付開始（periods の1限の start − checkin.opens_before）から、この時刻までは、どんなときも消さない
        //                    （デプロイの cache:clear などで「最後に消し終えた日」が消えても、朝の受付の混雑と重ならないように。
        //                     最後の時限の end のほうが遅ければ、その時刻まで）
        //                    2日以上消せていないときは、授業の時間帯の外なら、時刻にかかわらず消す（夕方にアクセスがない学校でも止まらないように）
        //                    ※ 授業の時間帯にしかアクセスがない学校では、リクエストからは消せないので、cron（records:prune）を動かす
        //   lottery        … リクエストの何回に1回、「消す時期か」を調べるか（[当たり, 回数]。毎回キャッシュを読まないように）
        //   chunk          … 1回の DELETE で消す行数
        //   budget_seconds … 1回に消し続けてよい秒数（過ぎたら、残りは次のきっかけで続ける）
        //                    after_response は PHP の max_execution_time（ふつう 30 秒）より短く、
        //                    queue は queue:work の --timeout（ふつう 60 秒）と、キューの retry_after（90 秒）より短くする
        'prune' => [
            'mode' => env('RETENTION_PRUNE', 'after_response'),
            'run_after' => '16:40',
            'lottery' => [1, 20],
            'chunk' => 500,
            'budget_seconds' => [
                'after_response' => 20,
                'queue' => 50,
                'lazy' => 1,
            ],
        ],
    ],

    // 回数制限：1分あたりの回数（App\Providers\AppServiceProvider の RateLimiter::for() で使う）
    //   既定は本番の値。大人数で一度に試すとき（同じ教師のログインID・同じ接続元で何十人も受け付ける、など）だけ、
    //   .env の RATE_LIMIT_* で上げる（.env.example にレビューのときの値の例がある）。上げたままにしない
    //   *_queued … 端末にためておいた受付の送り直し。受付の場の送信とは別に数える
    //              （回線が戻った直後に、たまった分の送り直しで、受付の場の回数を使い切らないように）
    //              かざした・写した時刻（captured_at）から checkin.queued_after_seconds 秒より遅れて届き、
    //              その時刻で出席・遅刻を判定する送信だけを、送り直しとして数える（App\Services\Checkin\QueuedCheckin）
    //   *_total  … 受付の場の送信と送り直しの合計。captured_at も端末の申告なので、遅れたふりをしても、これより多くは送れない
    //              受付の場の枠 ＋ 送り直しの枠の半分（2つの枠を両方使い切るほどの送信は、ふだんの受付では起きない）
    //   回数は cache.limiter の場所で数える（config/cache.php。file では同時に届いた分を数え漏らす）
    'rate_limits' => [
        'login' => (int) env('RATE_LIMIT_LOGIN', 5),                                  // ログイン：ログインID ＋ パソコン（IP）ごと（管理者・教師・カメラで共通）
        'login_ip' => (int) env('RATE_LIMIT_LOGIN_IP', 60),                           // ログイン：パソコン（IP）ごと（ログインIDを替えながら試されないように。始業前に、学校の同じ IP から大勢がログインするので大きめ）
        'password' => (int) env('RATE_LIMIT_PASSWORD', 5),                            // パスワード変更：教師ごと
        'checkin' => (int) env('RATE_LIMIT_CHECKIN', 120),                            // 先生の受付：教師ごと
        'checkin_queued' => (int) env('RATE_LIMIT_CHECKIN_QUEUED', 120),              // 先生の受付の、端末にためておいた分の送り直し：教師ごと
        'checkin_total' => (int) env('RATE_LIMIT_CHECKIN_TOTAL', 180),                // 先生の受付の、受付の場と送り直しの合計：教師ごと
        'camera_checkin' => (int) env('RATE_LIMIT_CAMERA_CHECKIN', 120),              // 教室のカメラの受付：カメラごと
        'camera_checkin_queued' => (int) env('RATE_LIMIT_CAMERA_CHECKIN_QUEUED', 120), // 教室のカメラの受付の、端末にためておいた分の送り直し：カメラごと
        'camera_checkin_total' => (int) env('RATE_LIMIT_CAMERA_CHECKIN_TOTAL', 180),  // 教室のカメラの受付の、受付の場と送り直しの合計：カメラごと
        'camera_lessons' => (int) env('RATE_LIMIT_CAMERA_LESSONS', 60),               // 教室のカメラの「いまの授業」の読み直し：カメラごと（ふだんは1分に1回ほど）
        'face_match' => (int) env('RATE_LIMIT_FACE_MATCH', 60),                       // 照合テスト：管理者ごと
        'card_match' => (int) env('RATE_LIMIT_CARD_MATCH', 120),                      // 入校証の照合・登録（読み取り・生徒の検索・登録の合計）：管理者ごと
        'csp_report' => (int) env('RATE_LIMIT_CSP_REPORT', 30),                       // CSP の違反の知らせ（POST /csp-report。だれでも送れる）：接続元ごと
        // 出席URL（/remote/{token}。だれでも送れる）。教室では生徒みんなが学校の同じ接続元から送ることがあるので、
        //   接続元の枠は出席URLごとに分け（ほかの授業の受付と混ざらない）、1つの授業の人数に合わせて大きめにする
        'remote_identify' => (int) env('RATE_LIMIT_REMOTE_IDENTIFY', 10),             // 学籍番号とキーワード：学籍番号＋接続元ごと（ほかの接続元からは、本人を締め出せない）
        'remote_identify_session' => (int) env('RATE_LIMIT_REMOTE_IDENTIFY_SESSION', 20), // 学籍番号とキーワード：ブラウザ（セッション）ごと
        'remote_identify_link' => (int) env('RATE_LIMIT_REMOTE_IDENTIFY_LINK', 200),  // 学籍番号とキーワード：出席URL＋接続元ごと（学籍番号やキーワードを替えながら試されないように）
        'remote_checkin_session' => (int) env('RATE_LIMIT_REMOTE_CHECKIN_SESSION', 20), // 顔認証：ブラウザ（セッション）ごと
        'remote_checkin_link' => (int) env('RATE_LIMIT_REMOTE_CHECKIN_LINK', 200),    // 顔認証：出席URL＋接続元ごと
    ],

    // パスワードの間違い（App\Services\Auth\LoginAttempts）。どちらかを超えたら、decay_seconds 秒たつまで受け付けない
    //   max        … ログインID ＋ 接続元（IP）ごと。わざと間違えて止めても、止まるのはその接続元からだけ
    //   max_per_id … ログインIDごと（接続元をまとめて）。接続元を替えながら試し続けても、合わせてこの回数で止まる
    //                ほかの人がたくさんの接続元から、わざと間違えて止めることもできるので、max より多めにする
    //   リバースプロキシの後ろに置くときは、config/trustedproxy.php（.env の TRUSTED_PROXIES）も設定する（でないと、接続元がみなプロキシの IP になる）
    //   teacher … 教師のログイン画面
    //   admin   … 管理者のログイン画面（すべての顔写真を見られるので、止める時間を長くする）
    //   camera  … カメラのログイン画面
    //   kiosk   … 教室のカメラの画面のパスワード確認（先生のログインID・カメラのパスワードのどちらも。App\Services\CameraUnlock）
    //             教室の端末は生徒も触れるので、ログイン画面とは別に数える（ここでわざと間違えても、先生やカメラのログインは止まらない）
    //             ログイン画面で止まっているログインIDは、教室の端末でも受け付けない
    'password_attempts' => [
        'teacher' => ['max' => 10, 'max_per_id' => 50, 'decay_seconds' => 15 * 60],
        'admin' => ['max' => 10, 'max_per_id' => 50, 'decay_seconds' => 30 * 60],
        'camera' => ['max' => 10, 'max_per_id' => 50, 'decay_seconds' => 15 * 60],
        'kiosk' => ['max' => 10, 'max_per_id' => 50, 'decay_seconds' => 15 * 60],
    ],

    // ログインしたことがある端末（App\Services\Auth\KnownDevices）
    //   ログインに成功した端末に、暗号化したクッキーを置く。次からは、そのログインIDの、その端末の枠だけで数える
    //   （rate_limits の login 回／分と、password_attempts の max 回）。同じ学校の回線（IP）のだれかがわざと間違え続けても、本人は止まらない
    //   出席URLで一度出席できたブラウザも、同じクッキーで見分けて、接続元の枠ではなく、学籍番号ごとの枠で数える
    //   （rate_limits の remote_identify・remote_checkin_session 回／分。App\Services\Checkin\KnownStudentBrowser）
    //   days … クッキーを残す日数（ログイン・出席URLでの出席のたびに延びる）
    'known_devices' => [
        'days' => 180,
    ],

    // 出席URLの回数制限を、管理者がしばらくの間だけ緩める（App\Services\Checkin\RemoteLimitRelief。管理者の「照合」→「出席URLの回数制限」）
    //   一度出席できたブラウザは、もともと別の枠なので止まらない（上の known_devices）。はじめてのブラウザの生徒のためのもの
    //   minutes    … 緩めておく時間（分）。過ぎたら、自動でもとに戻る
    //   multiplier … 緩めている間、出席URL＋接続元ごとの上限（rate_limits の remote_identify_link・remote_checkin_link）を何倍にするか
    'remote_limit_relief' => [
        'minutes' => 10,
        'multiplier' => 5,
    ],

    // 教室のカメラの画面のパスワード確認：カメラごと・IP アドレスごとの間違い（App\Services\CameraUnlock）
    //   decay_seconds 秒の間に max_attempts 回まで（合っていたら数え直す）
    'camera_unlock' => [
        'max_attempts' => 5,
        'decay_seconds' => 60,
    ],

    // 管理者の画面（ログイン画面を含む）を開ける接続元（App\Http\Middleware\RestrictAdminIps）
    //   .env の ADMIN_ALLOWED_IPS にカンマ区切りで書く（例：10.0.0.0/8,192.168.1.10）
    //   * ならどこからでも開ける。空なら、本番（APP_ENV=production）ではだれも開けない（開発の環境では絞らない）
    //   リバースプロキシの後ろに置くときは、config/trustedproxy.php（.env の TRUSTED_PROXIES）も設定する（でないと、プロキシの IP で判定される）
    'admin_allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_ALLOWED_IPS', ''))))),
];
