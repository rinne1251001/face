<?php

return [
    // resources/js/face-engine.js の MODEL_VERSION と必ず一致させる
    'model_version' => env('FACE_MODEL_VERSION', 'human-3.3.6-faceres'),

    // 判定しきい値（コサイン類似度）。初期値は仮なので、照合テスト画面で実測して調整する
    'threshold' => (float) env('FACE_MATCH_THRESHOLD', 0.75),

    // 1位と2位の人物の類似度の差がこれ未満なら「判定保留」にする
    'margin' => (float) env('FACE_MATCH_MARGIN', 0.05),

    'min_dimension' => 64,
    'max_dimension' => 2048,
    'max_samples_per_request' => 10,

    // なりすまし対策（Human の antispoof・liveness。0〜1 で、1 に近いほど本物の顔）
    //   しきい値は、ここだけに書く（サーバーの判定 LivenessCheck と、ブラウザの判定 face-engine.js の両方が使う。
    //   ブラウザには、画面の partials.face-config で渡す）。初期値は仮なので、教室で実測して決める
    'min_real' => (float) env('FACE_MIN_REAL', 0.4),
    'min_live' => (float) env('FACE_MIN_LIVE', 0.6),

    // 顔が似ている生徒どうしの紐づけ（App\Services\Face\FaceLookalikes。face_lookalikes）
    //   顔認証の受付では「いまの授業の受講者」に、そのそっくりさんを足した顔ぶれの中だけで照合する（全校では探さない）
    //   受講者でないそっくりさん（隣のクラスの双子など）がカメラの前に立ったとき、受講者のだれかとして記録しないため
    //   similarity … 登録した顔写真の平均ベクトルどうしの類似度が、これ以上の2人を紐づける
    //                本人と認めるしきい値（threshold）より低くする（0.65〜0.7 程度）。
    //                threshold 以上にすると、紐づかないのに取り違えが起こりうる2人ができる
    //   full_rebuild_ratio … 写真が変わった生徒がこの割合を超えたら、変わった生徒の分だけでなく全員分を計算し直す
    'lookalike' => [
        'similarity' => (float) env('FACE_LOOKALIKE_SIMILARITY', 0.68),
        'full_rebuild_ratio' => 0.3,
        'lock_seconds' => 600,
    ],

    // 照合の索引（App\Services\Face\FaceIndex）
    'index' => [
        // 平均ベクトルで絞り込む人数（この人たちの写真とだけ比べる。受付の候補の中でも、照合テストの全校でも）
        'identify_candidates' => (int) env('FACE_IDENTIFY_CANDIDATES', 5),
        // 照合テストの画面に出す候補の数
        'display_candidates' => 3,
        // 作り直しのロックを持っていられる秒数と、最初の1回だけでき上がりを待つ秒数
        'build_lock_seconds' => 60,
        'build_wait_seconds' => 15,
        // 復号済みの平均ベクトルを、どこに置いておくか（版番号ごと）
        //   auto    … APCu が使えれば APCu、使えなければプロセスのメモリ（Octane・キューのワーカー）
        //   apcu    … APCu だけ（使えなければ置かない）
        //   process … プロセスのメモリだけ
        //   none    … 置かない（毎回キャッシュから読んで復号する）
        'memory' => env('FACE_INDEX_MEMORY', 'auto'),
        // APCu に置く秒数（版番号がキーに入るので、古い版が残っても使われない）
        'memory_ttl_seconds' => 3600,
        // 受付の候補（受講者とそのそっくりさん）の写真の特徴量と平均ベクトル（verify・identifyAmong で使う）も、
        // 復号したものを memory と同じ場所に置く（「版番号＋候補の顔ぶれ」ごと。受付のたびに何百枚も復号しないように）
        //   roster_memory_ttl_seconds … 置いておく秒数（授業の受付時間より少し長く）
        //   roster_memory_max_samples … 一度に置く写真の枚数の上限（大人数の授業で APCu を使い切らないように。超えたら置かない）
        //   warm_ahead_seconds … 教室のカメラが授業の一覧を読み直すとき、この秒数のうちに受付が始まる授業の候補も用意しておく
        'roster_memory_ttl_seconds' => 1800,
        'roster_memory_max_samples' => 2000,
        'warm_ahead_seconds' => 600,
        // 照合の索引の版（DB の face_index_state）を、APCu とプロセスのメモリに置く秒数（照合のたびに DB に聞かない）
        //   写真を消した・生徒を停止した直後の、最大この秒数だけ、前の版で照合することがある。0 なら置かない
        'version_cache_seconds' => 5,
        // 写真や生徒の有効・停止が変わったあと、索引をいつ作り直すか（App\Services\Face\FaceIndexVersion::bump()）
        //   after_response … 変更したリクエストの返事を返したあと、同じ PHP のプロセスで作り直す（キューのワーカーはいらない）
        //                    PHP-FPM なら、管理者は作り直しを待たない（Apache の mod_php などでは、返事がその分遅れる）
        //   queue          … キューのジョブにする（queue:work を常に動かせる環境向け）
        //   lazy           … 前もって作らない。そっくりさんの紐づけは、教室のカメラが授業の一覧を読み直すときや、
        //                    先生が受付の画面を開いたときに計算し直す。全校の索引は、照合テストの画面で使うときに作る
        //   どれでも、作り直すのは全校の索引（平均ベクトル）と、そっくりさんの紐づけ（写真が変わった生徒の分だけ）
        //   受付の通信のあと（授業の一覧の読み直し・受付の画面）では、そっくりさんの紐づけの全員分は計算しない。
        //   全員分が必要なとき（キャッシュを消した直後など）は、queue ならジョブ、それ以外は faces:lookalikes --if-stale
        //   （routes/console.php の10分ごと）で計算する
        'rebuild' => env('FACE_INDEX_REBUILD', 'after_response'),
    ],

    // 送られた特徴量の使い回し（リプレイ）の検知（App\Services\Face\ReplayGuard）
    //   本物のカメラで撮り直せば、同じ人でも特徴量は少しずつ違う。過去の送信とほとんど同じ特徴量は、
    //   保存しておいた値を送り直したものとみなして断る
    //   まったく同じ値の送り直しは、特徴量の HMAC（checkin_embeddings.fingerprint）で、復号せずに索引から見つける
    //   ほとんど同じ値（少しだけ変えた値）は、新しい順に max_compare 件だけ復号して比べる
    //   比べない古い分は、特徴量を消して HMAC だけを残す（max_compare を増やしても、消した分は戻らない）
    'replay' => [
        'enabled' => (bool) env('FACE_REPLAY_ENABLED', true),
        'similarity' => (float) env('FACE_REPLAY_SIMILARITY', 0.995), // これより近ければ使い回しとみなす
        'window_days' => 30,   // 何日前までの送信と比べるか（これより古い記録は 1日1回消す。config/school.php の retention.prune）
        'max_compare' => 20,   // 1人あたり、新しい順に何件まで復号して比べるか（同じ値の送り直しは、件数にかかわらず HMAC で見つける）
    ],

    // 生体データ専用の暗号化の鍵（App\Services\Face\FaceDataEncrypter）
    //   顔の特徴量・顔写真・照合の索引とそっくりさんの紐づけの控えを、APP_KEY（セッション・クッキーの鍵）とは別の鍵で暗号化する
    //   key             … 今の鍵（php artisan faces:key で作る。APP_KEY と同じ base64:… の形）。空なら APP_KEY を使う（開発環境）
    //   previous_keys   … 前の鍵（カンマ区切り）。読むときだけ使う。鍵を替えたら faces:reencrypt で暗号化し直し、終わったら空にする
    //   accept_app_key  … key を入れたあとも、APP_KEY（と APP_PREVIOUS_KEYS）で暗号化したものを読むか
    //                     （APP_KEY から移るとき。faces:reencrypt が終わったら false にする）
    'encryption' => [
        'key' => env('FACE_DATA_KEY', ''),
        'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('FACE_PREVIOUS_DATA_KEYS', ''))))),
        'accept_app_key' => (bool) env('FACE_ACCEPT_APP_KEY', false),
    ],

    // 顔写真の保存（App\Services\Face\FaceImageStore）
    //   写真は暗号化してから storage/app/private に置く。フォルダ名は生徒ID から推測できない値にする
    'images' => [
        'directory' => 'faces',
        // これより大きい画像は受け付けない（展開でメモリを使い切らないように。GD は1画素あたり約4バイト使うので、
        // 1920×1920 で約15MB。登録の画面はカメラの映像（1280×720 など）から写すので、これで足りる）
        'max_pixels' => 1920 * 1920,
        'jpeg_quality' => 90,         // 再エンコードするときの画質（EXIF などのメタデータは、このとき落ちる）
    ],
];
