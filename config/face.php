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
    //   ブラウザの face-quality.js の minReal・minLive と同じ値にする。初期値は仮なので、教室で実測して決める
    'min_real' => (float) env('FACE_MIN_REAL', 0.6),
    'min_live' => (float) env('FACE_MIN_LIVE', 0.6),

    // 照合の索引（App\Services\Face\FaceIndex）
    'index' => [
        // 入校証なしの照合で、平均ベクトルで絞り込む人数（この人たちの写真とだけ比べる）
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
        // 受講者の顔写真の特徴量（入校証ありの verify・入校証なしで先に受講者と比べる identifyWithin で使う）も、
        // 復号したものを memory と同じ場所に置く（「版番号＋受講者の顔ぶれ」ごと。受付のたびに何百枚も復号しないように）
        //   roster_memory_ttl_seconds … 置いておく秒数（授業の受付時間より少し長く）
        //   roster_memory_max_samples … 一度に置く写真の枚数の上限（大人数の授業で APCu を使い切らないように。超えたら置かない）
        'roster_memory_ttl_seconds' => 1800,
        'roster_memory_max_samples' => 2000,
        // 写真や生徒の有効・停止が変わったあと、索引をいつ作り直すか（App\Services\Face\FaceIndexVersion::bump()）
        //   after_response … 変更したリクエストの返事を返したあと、同じ PHP のプロセスで作り直す（キューのワーカーはいらない）
        //                    PHP-FPM なら、管理者は作り直しを待たない（Apache の mod_php などでは、返事がその分遅れる）
        //   queue          … キューのジョブにする（queue:work を常に動かせる環境向け）
        //   lazy           … 前もって作らない（次に全校で照合したリクエストが作る。そのとき、ほかのリクエストは直前の版を使う）
        'rebuild' => env('FACE_INDEX_REBUILD', 'after_response'),
    ],

    // 送られた特徴量の使い回し（リプレイ）の検知（App\Services\Face\ReplayGuard）
    //   本物のカメラで撮り直せば、同じ人でも特徴量は少しずつ違う。過去の送信とほとんど同じ特徴量は、
    //   保存しておいた値を送り直したものとみなして断る
    //   まったく同じ値の送り直しは、特徴量の HMAC（checkin_embeddings.fingerprint）で、復号せずに索引から見つける
    //   ほとんど同じ値（少しだけ変えた値）は、新しい順に max_compare 件だけ復号して比べる
    'replay' => [
        'enabled' => (bool) env('FACE_REPLAY_ENABLED', true),
        'similarity' => (float) env('FACE_REPLAY_SIMILARITY', 0.995), // これより近ければ使い回しとみなす
        'window_days' => 30,   // 何日前までの送信と比べるか（これより古い記録は 1日1回消す。config/school.php の retention.prune）
        'max_compare' => 20,   // 1人あたり、新しい順に何件まで復号して比べるか（同じ値の送り直しは、件数にかかわらず HMAC で見つける）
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