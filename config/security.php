<?php

// セキュリティのためのレスポンスヘッダー（App\Http\Middleware\SecurityHeaders）
//   すべての画面・JSON・ファイルの返事に付ける（bootstrap/app.php で、全体のミドルウェアに入れている）
return [

    // CSP（Content-Security-Policy）：スクリプト・CSS・画像などを読み込んでよい場所
    //   ほかのサイトへの埋め込みの禁止（frame-ancestors 'none'）などの基本の部分は、mode にかかわらず、いつも止める
    //   読み込み先の細かい決まり（自分のサイト・nonce を付けたインラインだけ）は、mode で扱いを変える
    //     report-only … 違反を記録するだけで止めない（Content-Security-Policy-Report-Only。既定）
    //                    storage/logs/csp-*.log に違反が出なくなったのを確かめてから enforce にする
    //     enforce     … 違反したものを、ブラウザが読み込まない・動かさない
    //     off         … 細かい決まりは送らない（基本の部分だけ）
    'csp' => [
        'mode' => env('SECURITY_CSP_MODE', 'report-only'),

        // 違反をサーバーに送らせて、ログ（logging.php の csp）に残すか（POST /csp-report）
        'report' => (bool) env('SECURITY_CSP_REPORT', true),
    ],

    // HSTS（Strict-Transport-Security）：「このサイトは https でしか開かない」とブラウザに覚えさせる
    //   https で開いたときだけ付ける（リバースプロキシの後ろでは、config/trustedproxy.php（.env の TRUSTED_PROXIES）を設定しないと https と分からない）
    //   一度覚えさせると、max_age 秒たつまで http に戻せないので、短い期間から始める
    //   https で問題なく動くのを確かめたら、1年（31536000）まで延ばす。0 なら付けない
    //   include_subdomains … 同じドメインの下のほかのサービス（*.学校.ac.jp）にも https を強いる。ほかのサービスも
    //                        すべて https だと確かめるまでは false のままにする
    'hsts' => [
        'max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 300),
        'include_subdomains' => (bool) env('SECURITY_HSTS_INCLUDE_SUBDOMAINS', false),
    ],

];
