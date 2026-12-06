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
        //   max_client_lag_seconds  … 端末の時刻が、サーバーに届いた時刻より何秒前までなら信じるか（通信の遅れ・送り直しの分）
        //   max_client_lead_seconds … 端末の時刻が、サーバーに届いた時刻より何秒先までなら信じるか（端末の時計が少し進んでいる分）
        //   この範囲の外なら、端末の時計が狂っているとみなして、サーバーに届いた時刻で判定する
        'max_client_lag_seconds' => 120,
        'max_client_lead_seconds' => 5,
    ],

    // 記録を残す日数（これより古い記録は、毎日 3:10 に消す。routes/console.php の model:prune）
    //   match_logs … 顔認証の照合ログ（出席記録からのつながりは消えるが、出席記録そのものは残る）
    //   card_reads … 入校証をタッチした記録（だれが・いつ。居場所の記録になるので短めにする）
    //   face_samples_days_after_leave … 照合の対象から外した（卒業・退学・停止）生徒の顔写真と特徴量を、外してから何日残すか
    //                                    （students.deactivated_at から数える。停止のあと戻すなら、この日数のうちに戻す。過ぎたら登録し直し）
    'retention' => [
        'match_logs_days' => 365,
        'card_reads_days' => 90,
        'face_samples_days_after_leave' => 90,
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
];