<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| 信頼するリバースプロキシ・ロードバランサー
|--------------------------------------------------------------------------
| Laravel の TrustProxies（標準で全リクエストに入っているミドルウェア）が、ここを読む
| ここに書いた接続元から届いたリクエストだけ、X-Forwarded-For・X-Forwarded-Proto などを信じて、
| $request->ip()（本当の接続元）と https かどうかを決める
|
| これを設定しないでプロキシの後ろに置くと、$request->ip() がすべてプロキシの IP になり、
|   ・接続元ごとの回数制限（ログイン・出席URLなど。config/school.php の rate_limits）を、学校全体で1つの枠として使ってしまう
|   ・パスワードの間違いの数（LoginAttempts）を、接続元ごとに数えられない
|   ・管理画面を開ける接続元（ADMIN_ALLOWED_IPS）が、全員締め出されるか、全員通るかのどちらかになる
|   ・監査ログ・照合ログの IP アドレスが、どれもプロキシの IP になる
|   ・https で開いても、http と判定される（セキュアなクッキー・HSTS が付かない）
|
| .env の TRUSTED_PROXIES に、プロキシの IP アドレス（または CIDR）をカンマ区切りで書く。例：TRUSTED_PROXIES=10.0.0.10,10.0.1.0/24
| 空なら、どの接続元も信じない（プロキシを置かずに、直接受けるとき）
| * は使わない（だれでも X-Forwarded-For を付けて、接続元を偽れるようになるため）。書いても外す（App\Support\TrustedProxyList）
*/

use App\Support\TrustedProxyList;

return [
    'proxies' => TrustedProxyList::parse(env('TRUSTED_PROXIES')),
];
