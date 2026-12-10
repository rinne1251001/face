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
        //                             （同じ日の分だけ。日付をまたいだ送信は、サーバーに届いた時刻で判定する）
        'max_client_lag_seconds' => 120,
        'max_client_lead_seconds' => 5,
        'max_delayed_seconds' => 6 * 3600,

        // 受付ごとにサーバーが発行する使い捨ての値（App\Services\Checkin\ChallengeIssuer）
        //   ttl_seconds … 発行してから、この秒数のうちに撮った顔だけ受け付ける（端末は回線が切れても使えるよう、何個か先にもらっておく）
        //   batch       … 1回に発行する数（端末がためておく数）
        //   actions     … 顔認証のときに求める動作（face-checkin.js の ACTION_CHECKS と同じキー）
        'challenge' => [
            'enabled' => (bool) env('CHECKIN_CHALLENGE_ENABLED', true),
            'ttl_seconds' => 15 * 60,
            'batch' => 5,
            'actions' => ['turn_left', 'turn_right', 'nod'],
            'retention_days' => 7, // 使い終わった・期限切れの値を残す日数（1日1回消す。retention.prune）
        ],
    ],

    // キャッシュ（App\Support\LockedCache を使う。作り直すのは1つのリクエストだけ）
    'cache' => [
        'room_lessons_ttl_seconds' => 60,    // 教室ごとの「その日の授業」（ClassroomLessonCache）
        'subject_lessons_ttl_seconds' => 60, // 授業ごとの「その日の時限とクラス」（SubjectLessonCache）
        'build_lock_seconds' => 10,          // 作り直しのロックを持っていられる秒数
        'build_wait_seconds' => 5,           // ほかのリクエストの作り直しを待つ秒数（過ぎたら自分で作る）
    ],

    // 管理者の「入校証の照合・登録」：登録の直前、何分以内のタッチの記録にも生徒を付けるか
    'card_match' => [
        'link_recent_minutes' => 5,
    ],

    // 記録を残す日数（これより古い記録は、1日1回消す。消し方は下の prune）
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
        //                    2日以上消せていないときは、時刻にかかわらず消す（夕方にアクセスがない学校でも止まらないように）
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
    'rate_limits' => [
        'login' => 5,            // ログイン：ログインID ＋ パソコン（IP）ごと（管理者・教師で共通）
        'password' => 5,         // パスワード変更：教師ごと
        'checkin' => 120,        // 先生の受付：教師ごと
        'camera_checkin' => 120, // 教室のカメラの受付：カメラごと
        'face_match' => 60,      // 照合テスト：管理者ごと
        'card_match' => 120,     // 入校証の照合・登録（読み取り・生徒の検索・登録の合計）：管理者ごと
    ],

    // 教師のパスワードの間違い（ログインIDごと。ログイン画面とカメラのパスワード確認で同じ数を使う。App\Services\Auth\LoginAttempts）
    //   どのパソコン・どのカメラから試しても、合わせてこの回数を超えたら、decay_seconds 秒たつまで受け付けない
    //   （ほかの人がわざと間違えて止めることもできるので、回数は少なすぎないようにする）
    'teacher_password_attempts' => [
        'max' => 10,
        'decay_seconds' => 15 * 60,
    ],
];