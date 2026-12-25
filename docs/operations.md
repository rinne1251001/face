# 運用の手順書

本番のサーバーで必ず設定するものと、更新したときの手順をまとめる。設定の意味は、それぞれの設定ファイル（`config/`・`.env.example`）のコメントにも書いてある。

## 必ず設定するもの

### PHP-FPM：待ち時間の上限と、受付用のプール（必須）

受付（教室のカメラ・先生の画面の受付・出席URL）は、管理の画面と**別のプール**で動かし、上限を 15 秒にする。端末は 8 秒で待つのをやめて送り直すので、それより長く動かしても結果は使われない。

```ini
; /etc/php/8.5/fpm/pool.d/www.conf（管理の画面など）
request_terminate_timeout = 30s
```

```ini
; /etc/php/8.5/fpm/pool.d/checkin.conf（受付用）
[checkin]
user = www-data
group = www-data
listen = /run/php/php8.5-fpm-checkin.sock
listen.owner = www-data
listen.group = www-data
pm = static
pm.max_children = 20 ; メモリに合わせる（目安：受付の端末の数 × 2）
request_terminate_timeout = 15s
php_admin_value[mysqlnd.net_read_timeout] = 10
```

```nginx
# http { } の中：URL で、どちらのプールに渡すかを決める
upstream fpm_www     { server unix:/run/php/php8.5-fpm.sock; }
upstream fpm_checkin { server unix:/run/php/php8.5-fpm-checkin.sock; }
upstream fpm_remote  { server unix:/run/php/php8.5-fpm-remote.sock; }
map $request_uri $fpm_pool {
    default                                   fpm_www;
    ~^/camera/                                fpm_checkin;
    ~^/remote/                                fpm_remote;   # 出席URLは、さらに別のプール（下の nginx の節）
    ~^/teacher/subjects/[0-9]+/checkin        fpm_checkin;
}
# server { } の location ~ \.php$ の中：fastcgi_pass を、これに変える
#   fastcgi_pass $fpm_pool;
```

これを設定しないと、データベースなどの返事を待ったまま止まったリクエストが、PHP-FPM のワーカーを持ち続ける。朝の受付で送り直しが重なると、ワーカーが全部ふさがって、学校全体の受付が止まる。プールを分けておけば、管理の画面の重い処理（集計・一斉追加）がワーカーをふさいでも、受付は動く。

ほかの上限では代わりにならない。それぞれが切るものが違う。

| 設定 | 切るもの |
| --- | --- |
| `CHECKIN_TIME_LIMIT`（10秒） | 受付の、PHP 自身の計算の時間だけ（データベースを待っている時間は数えない） |
| `DB_CONNECT_TIMEOUT`（3秒） | データベースにつなぐときの待ち時間だけ |
| `DB_LOCK_WAIT_TIMEOUT`（5秒） | 行ロックの待ち時間だけ |
| `mysqlnd.net_read_timeout`（10秒） | つながったあと、1つの SQL の返事を待つ時間だけ。既定は 86400 秒（1日）で、データベースが黙ったまま止まると、切れない |
| `request_terminate_timeout` | 待ち時間も含めた、リクエスト全体 |

- 返事を返したあとの処理（古い記録の削除・照合の索引の作り直し）は、この時間に数えられない（`request_terminate_timeout_track_finished` の既定が `no` のため。`yes` にしない）。
- `mysqlnd.net_read_timeout` は、`DB_LOCK_WAIT_TIMEOUT`（5秒）より長く、`request_terminate_timeout`（15秒）より短くする。切れたときは例外になって記録が残り、端末が送り直す。`request_terminate_timeout` で止められると、アプリのログには何も残らない。
- 受付用のプールだけに入れる。`php.ini` に入れると、管理の画面の重い集計や、cron・`migrate` の長い SQL まで 10 秒で切れる。

確かめ方：`php-fpm8.5 -tt 2>&1 | grep -E "\[www\]|\[checkin\]|request_terminate_timeout|net_read_timeout"` で、`www` が `30s`、`checkin` が `15s` と `10` であること（`0s` は上限なし）。

### nginx：出席URLとログイン画面の、送り過ぎを止める（`limit_req`）（必須）

出席URL（`/remote/…`）は、だれでも開ける。学校の中では、生徒みんなが同じ接続元（IP）から送るので、接続元だけで回数を決めると、だれか1人が送り続けるだけで、その回線の全員が使えなくなる。そこで、画面を開いたブラウザに**整理券**（署名付きのクッキー `remote_ticket`）を配り、整理券ごとに数える。

| 送ってきたもの | nginx がすること |
| --- | --- |
| 整理券のない送信（画面を開かずに送り続ける） | アプリに渡さずに断る（403）。ほかの生徒の枠は減らない |
| 同じ整理券での送り過ぎ | その整理券だけを断る（429）。ほかの生徒の枠は減らない |
| 画面を開く送信・整理券を集めて送り続ける | 接続元ごとの合計を、サーバーが処理できる量までに抑える（429）。断る分は選ばないので、生徒の画面が自動で送り直せば、そのうち必ず通る |
| 出席URLで出席できたことがあるブラウザ | 整理券の種類が違い（`k`）、接続元ごとの合計では数えない |

1. 秘密の値を1つ作り、`.env` に入れる。同じ値を、下の nginx の設定にも入れる（`php artisan config:cache` もやり直す）。

```bash
openssl rand -hex 32      # 出てきた値を .env の REMOTE_TICKET_SECRET= に入れる
```

2. nginx に、次の設定を足す。

```nginx
# http { } の中
# 出席URLの整理券（クッキー remote_ticket。アプリが、画面を開いたブラウザに配る）が本物かを確かめる
#   中身は「種類.期限.乱数.署名」。種類は n（はじめての人）か k（出席URLで出席できたことがあるブラウザ）
map $cookie_remote_ticket $remote_ticket_body {
    "~^(?<remote_b>[nk]\.[0-9]+\.[0-9a-f]+)\.[A-Za-z0-9_-]+$" $remote_b;
    default "";
}
map $cookie_remote_ticket $remote_ticket_link {
    "~^[nk]\.(?<remote_e>[0-9]+)\.[0-9a-f]+\.(?<remote_s>[A-Za-z0-9_-]+)$" "$remote_s,$remote_e";
    default "";
}
map $secure_link $remote_ticket { "1" $remote_ticket_body; default ""; }                          # 本物の整理券
map $remote_ticket $remote_no_ticket { "" $binary_remote_addr; default ""; }                      # 整理券がない：接続元ごと
map $remote_ticket $remote_first_time { "" ""; "~^n\." $binary_remote_addr; default ""; }         # はじめての人の合計：接続元ごと

limit_req_zone $remote_no_ticket       zone=remote_page:10m   rate=100r/s;  # 画面を開く（整理券をもらう）
limit_req_zone $remote_ticket          zone=remote_ticket:20m rate=2r/s;    # 整理券ごと
limit_req_zone $remote_first_time      zone=remote_first:10m  rate=50r/s;   # はじめての人の送信の合計
limit_req_zone $binary_remote_addr     zone=login:10m         rate=10r/s;
limit_req_status 429;
```

```nginx
# server { } の中
location ^~ /remote/ {
    secure_link $remote_ticket_link;
    secure_link_md5 "$remote_ticket_body ここに REMOTE_TICKET_SECRET と同じ値";

    # 画面を開く
    location ~ ^/remote/[A-Za-z0-9]+$ {
        limit_req zone=remote_page burst=300 nodelay;
        limit_req zone=remote_ticket burst=20 nodelay;
        error_page 429 /remote-busy.html;
        try_files $uri /index.php?$query_string;
    }
    # 学籍番号とキーワード・顔認証：整理券がなければ、アプリに渡さずに断る
    location ~ ^/remote/[A-Za-z0-9]+/(identify|checkin)$ {
        default_type application/json;
        if ($remote_ticket = "") { return 403 '{"result":"ticket"}'; }
        limit_req zone=remote_first burst=100 nodelay;
        limit_req zone=remote_ticket burst=20 nodelay;
        try_files $uri /index.php?$query_string;
    }
    return 404;
}
location = /remote-busy.html {
    internal;
}
location ~ ^/(admin|teacher|camera)/login$ {
    limit_req zone=login burst=50 nodelay;
    try_files $uri $uri/ /index.php?$query_string;
}
# /index.php/remote/… という書き方で、上の制限をすり抜けられないように
location ^~ /index.php/ {
    return 404;
}
```

3. 秘密の値を入れたファイルは、ほかの人が読めないようにする（`sudo chmod 640`。持ち主は root）。

4. **必ず確かめる。** `.env` と nginx の値が違うと、出席URLの送信が全部断られる。

```bash
nginx -t && sudo systemctl reload nginx
U=https://（サーバー）/remote/（今日の出席URLの40文字）
curl -s -o /dev/null -c /tmp/t "$U"                                        # 画面を開いて、整理券をもらう
curl -s -o /dev/null -w '%{http_code}\n' -b /tmp/t -H 'Accept: application/json' -X POST "$U/identify"   # 422 ならよい（403 なら、2つの値が違う）
curl -s -o /dev/null -w '%{http_code}\n' -X POST "$U/identify"             # 403（整理券がない）
```

- 出席URLは、受付用のプール（`checkin`）と分ける。上の `map $request_uri $fpm_pool` の `/remote/` を `fpm_remote` に変え、`checkin.conf` と同じ中身で、名前とソケットだけを変えたプール `remote`（`pm.max_children = 8`）を足す。出席URLに送り続けられても、教室のカメラと先生の受付のワーカーはふさがらない。
- `rate` は、サーバーの速さに合わせる。画面を1回開くのに PHP が 10〜15ms 使うので、毎秒100回で CPU 1つ半くらい。CPU が2つ以下のサーバーなら、`remote_page` を `50r/s` に下げる。生徒が 1,000人でいっせいに開いても、数秒の自動の開き直しで、全員が開ける。
- 教室のカメラと先生の受付（`/camera/checkin…`・`/teacher/subjects/…/checkin`）には、`limit_req` を付けない。
- リバースプロキシの後ろに置くときは、`set_real_ip_from`・`real_ip_header` も設定する（でないと、接続元がみなプロキシの IP になる）。

効き目（CPU 2つの環境に、nginx・PHP・データベース・送り続ける側を全部置いて測った。はじめて出席URLを使う生徒40人が、8秒の間に開き始める。待ち時間は、画面を開く・学籍番号・顔認証の3回を合わせた、断られて自動で送り直した時間も含む）

| 同じ接続元から送り続けた中身 | 全員が記録できたか | 待ち時間（まん中／いちばん長い） |
| --- | --- | --- |
| なし | 40/40 | 0.1秒／0.2秒 |
| 整理券なしの送信を毎秒300回 | 40/40 | 0.1秒／0.2秒 |
| 1つの整理券で毎秒300回 | 40/40 | 0.1秒／0.2秒 |
| 画面を開くのを毎秒150回 | 40/40 | 0.1秒／10.4秒 |
| 画面を開くのを毎秒300回 | 40/40 | 1.3秒／7.6秒 |
| 整理券を集めながら、合わせて毎秒300回 | 40/40 | 6.2秒／22.7秒 |

### APCu（必須）

照合に使う特徴量は、暗号化してデータベースに置いてある。APCu には、復号したものを PHP-FPM のワーカーどうしで共有して置く。APCu がなくてもエラーにはならないが、**受付のたびに、受講生全員分の写真を復号し直す**ので、受付が重なると CPU を使い切る。

| 受講生（写真は1人5枚） | APCu なし | APCu あり |
| --- | --- | --- |
| 40人 | 30〜40ms | 1.2ms |
| 80人 | 60ms | 2.1ms |
| 160人 | 125ms | 3.6ms |

（1回の照合の計算だけの時間。手元の環境で測った目安）

```bash
sudo apt install php8.5-apcu
```

```ini
; /etc/php/8.5/fpm/conf.d/99-face.ini（PHP-FPM が読む php.ini でもよい）
apc.enabled = 1
apc.shm_size = 128M
```

- `apc.shm_size` は 128M 以上にする（既定は 32M）。受講生 40人の授業1つで約 1MB を使い、同じ時間に開く授業の数だけ増える。ほかに、全校の平均ベクトルの分もいる。入りきらないと、置いたものが途中で消えて、復号し直しに戻る。
- プールの設定（`php_admin_value`）では変えられない。PHP-FPM を起動するときに一度だけ場所を取るので、変えたら PHP-FPM を再起動する（`reload` ではなく `restart`）。
- 同じ PHP-FPM のプールどうし（`www` と `checkin`）は、同じ場所を使う。復号した生体データが入るので、**ほかのアプリを同じ PHP-FPM で動かさない**。

確かめ方：`php-fpm8.5 -i | grep -E '^apc\.(enabled|shm_size)'` で、`apc.enabled` が `On`、`apc.shm_size` が `128M` であること（`php -i` は、コマンドのほうの設定なので、ここでは使わない）。

### 回数制限を数える場所（`CACHE_LIMITER`）

本番では `redis` にする（PHP の拡張 `php8.5-redis` もいる）。

```ini
CACHE_LIMITER=redis
```

- `database` のままでも、数え漏らしはない。ただし、枠を1つ数えるたびに、データベースに何度も聞く。受付1回につき、およそ16本の SQL がこの分で（入校証は31本のうち16本、顔認証は47本のうち16本。手元で数えた値）、`redis` にするとなくなる。
- `file` にはしない（同時に届いた分を数え漏らす）。
- Redis が止まると、受付も止まる（回数を数えられず、エラーになる）。Redis も、サーバーの起動と一緒に動くようにしておく。

### PHP：`max_input_vars`

```ini
; php.ini（PHP-FPM が読むほう。開発の環境では、php artisan serve が読む php.ini）
max_input_vars = 5000
```

PHP は、1回の送信で `max_input_vars` 個（既定 1000）までしか項目を受け取らず、うしろの項目を**黙って捨てる**。受講生の多い授業の編集・生徒の一斉追加・年度更新は、項目が1000個を超えることがある。

- この3つの画面は、大きな表を1つの項目（JSON）にまとめて送るので、ふだんは1000個を超えない。
- フォームの最後の印（`form_end`）が届かなければ、途中で切れたとみなして、何も保存しない（「送信した内容が途中で切れていたため、保存していません」と出る）。画面の JavaScript が動いていないときに起きるので、その予備として、この値も大きくしておく。

確かめ方：`php-fpm -i | grep max_input_vars` の値が `5000` であること（変えたら PHP-FPM を再起動する）。

### サーバーの時刻合わせ（NTP）

出席・遅刻は、**サーバーの時計**で決まる。端末の時計は、サーバーの時計に合わせてから使う。サーバーの時計が1分遅れていると、9:01 に来た生徒が「出席」になり、1分進んでいると、9:00 に来た生徒が「遅刻」になる。受付の始まり・終わりも、その分ずれる。必ず自動で合わせる。

```bash
# Linux（systemd）。chrony を入れてあれば chrony が、なければ systemd-timesyncd が動く
sudo timedatectl set-ntp true
```

- 学校のネットワークの外の NTP（UDP 123番）につながらないときは、学校の中の NTP サーバーを指定する。chrony なら `/etc/chrony/chrony.conf`（または `/etc/chrony.conf`）、systemd-timesyncd なら `/etc/systemd/timesyncd.conf` に書く。
- データベースや Web サーバーが別のサーバーなら、すべて合わせる。Docker などのコンテナは、動かしているサーバーの時計を使うので、そちらを合わせる。
- 時計を手で大きく戻さない（合わせるなら、授業のない時間にする）。打刻の順番や、使い捨ての値の期限が合わなくなる。

確かめ方（ずれは1秒以内にする。設定したときと、サーバーを再起動したときに見る）：

| 見るもの | コマンド | よい状態 |
| --- | --- | --- |
| 自動で合わせているか | `timedatectl` | `System clock synchronized: yes` と `NTP service: active` |
| どれだけずれているか（chrony） | `chronyc tracking` | `System time` が 1 秒未満 |
| どれだけずれているか（systemd-timesyncd） | `timedatectl timesync-status` | `Offset` が 1 秒未満（`ms`・`us`） |
| Windows（開発の環境） | `w32tm /query /status` | `Last Successful Sync Time`（最終正常同期時刻）が新しい |
| アプリの時刻 | `php artisan tinker --execute="echo now();"` | いまの日本時間と同じ（`APP_TIMEZONE=Asia/Tokyo`） |

### キュー（`queue:work` を動かすとき）

- `RebuildFaceIndex` の時間の上限は 80 秒。`config/queue.php` の `retry_after`（既定 90 秒。`DB_QUEUE_RETRY_AFTER`・`REDIS_QUEUE_RETRY_AFTER`）を、これより短くしない。短いと、同じジョブが2つ同時に動く。
- 生徒が多くて 80 秒で終わらないときは、ジョブは失敗になり、10分ごとの `faces:lookalikes --if-stale`（cron）が計算する。

### cron

**Web サーバー（PHP-FPM）と同じユーザー**で動かす。

```cron
# /etc/cron.d/face（6つ目の欄が、動かすユーザー。PHP-FPM のプールの user と同じにする）
* * * * * www-data cd /var/www/face && php artisan schedule:run >> /dev/null 2>&1
```

root など、ほかのユーザーで動かすと、その日の最初のログ（`storage/logs/*.log`）や `storage/framework/cache` のファイルが、そのユーザーのものになる。すると、受付のほうからは書けず、監査ログが残らない（受付は止まらない。書けなかった分は、PHP のエラーログに出る。下の「受付の監査ログ」）。

- 手で `php artisan` を動かすときと、キューのワーカーも同じ（`sudo -u www-data php artisan …`）。
- 動かしてしまったときは、`sudo chown -R www-data:www-data storage bootstrap/cache` で戻す。

確かめ方：`ps -o user= -C php-fpm8.5 | sort -u` に出る名前（`root` は親のプロセスなので除く）と、`ls -l storage/logs` の持ち主が同じであること。

| 時刻 | コマンド | すること |
| --- | --- | --- |
| 0:30 | `match-logs:aggregate` | 照合ログを日ごとに集計する（顔写真の一覧の成功率・そっくり一覧の件数） |
| 1:00 | `attendance:past-trends` | 終わった年度の、生徒ごとの月別の出席率などを数えておく（生徒の分析の「推移が似ている卒業生・退学生」）。まだ数えていない年度と、過去の出席を変えた年度だけ |
| 3:00 | `roster:year-end` | 年度が終わって、卒業・退学した生徒を停止し、続けない教師の「ログイン可」を外す（年度更新で決めておいた日になった人だけ） |
| 3:10 | `records:prune` | 保持期間を過ぎた記録・データベースに行がない顔写真のファイル・期限が切れたキャッシュを消す |
| 10分ごと | `faces:lookalikes --if-stale` | 顔が似ている生徒どうしの紐づけを、必要なときだけ計算し直す |

同じコマンドは重ねて動かさない（`withoutOverlapping()`）。停電や強制終了で途中で止まると、そのロックが残り、10分ごとのものは最大30分、1日1回のものは最大6時間、動かない（`routes/console.php`）。すぐに動かしたいときは `php artisan schedule:clear-cache` で外す。

cron を動かせない環境でも、一覧を開いたときや、ふつうのリクエストをきっかけに少しずつ進む（`roster:year-end`・`records:prune`・`attendance:past-trends` は、同じきっかけで続けて動く。授業の時間帯には動かない）。

- 行がない顔写真のファイルは、置いてから1日たったものだけを消す。`face_samples` に写真の行が1つもないときは、何も消さずに `storage/logs/laravel-*.log` に残す（つなぐデータベースを間違えたときのため）。
- 期限が切れたキャッシュは、動かしたサーバーの分だけを消す。Web サーバーが2台以上なら、それぞれで cron を動かす。
- 「推移が似ている卒業生・退学生」は、画面を開いたときには数えない。過去の年度の編集を許可して直した出欠は、次の日から反映される。すぐに反映したいときや、データベースを直接直したときは、授業のない時間に `php artisan attendance:past-trends --fresh` を動かす。

### 生体データ・入校証の鍵（`FACE_DATA_KEY`）

顔の特徴量・顔写真・入校証の IDm は、この鍵で暗号化している（空なら `APP_KEY`）。**鍵をなくすと、どれも戻せない**。データベースの控えとは別の場所に、鍵も控えておく。

## 出席・ログインの回数制限で、止まってしまったとき

学校の中では、みんなが同じ接続元（IP）になる。だれかがわざと送り続けても、ほかの人が止まらないようにしてある。

### ログインできない（「パスワードの間違いが続いたため…」）

- **ログインしたことがある端末**は、暗号化したクッキー（`known-device`。180日）で見分けて、その端末だけの枠で数える。同じ回線のだれかが間違え続けても、いつもの端末からはログインできる。
- はじめて使う端末・クッキーを消した端末は、接続元ごとに数えるので、止まることがある。時間（画面に出る分）を待つか、いつもの端末からログインする。
- この仕組みを入れた更新の直後は、どの端末にもクッキーがない。次にログインに成功したときから効く。先に、よく使う端末で一度ずつログインし直しておく。

### 出席URLで「混み合っています」と出る

だれかが同じ回線から送り続けているとき、サーバーは処理できる量までに抑えて、残りを断る。生徒の画面は、1〜2秒ごとに自動で送り直すので、**そのまま待てば通る**（上の「nginx：出席URLとログイン画面の、送り過ぎを止める」の表が目安）。

- 1分たっても通らないときは、画面に「少し待ってから、もう一度お願いします」と出る。もう一度「送信」を押す。
- 一度出席できたブラウザは、接続元ごとの合計では数えないので、画面を開ければ、ほとんど待たない。クッキーを消したブラウザ・ほかの人のスマホは、はじめての人と同じになる。
- 長く続くときは、nginx のアクセスログ（`/remote/` の 403・429）と Wi-Fi の管理画面で、送っている端末を探して切断する。急ぐときは、教室のカメラか先生の受付で受け付ける。
- 同じ整理券から1分に20回を超えて送ると、その画面だけが、しばらく止まる（`config/school.php` の `rate_limits` の `remote_identify`・`remote_checkin`）。

キーワードの間違いは、多すぎても受付を止めない（止めると、だれか1人が間違いを送り続けるだけで、ほかの生徒まで止まるため）。同じ出席URL・同じ接続元で、10分間に100回を超えたら、そのあいだに**はじめてのブラウザで記録した出席に「要確認」が付く**（`remote_wrong_keywords`）。先生は、出席一覧で本人が教室にいたかを確かめて、「確認済みにする」を押す。

## 停電・長い断線のあと

教室のカメラは、いつもログイン状態を保持する（ログイン画面に選択肢はない）。セッションが切れるほど（`SESSION_LIFETIME`。120分）長く回線が切れていても、つながれば自動でログインし直して、端末にためた受付を送る。人が操作しなくてよい。

- 受け付けるのは、かざした日のうちで、6時間以内のものだけ（`config/school.php` の `max_delayed_seconds`）。過ぎた分は、画面の「記録されなかった受付」に残るので、出席一覧で直す。
- 端末の電源が切れたときは、カメラの画面を開き直すと送られる（ためた受付は、ブラウザの中に残っている）。
- 端末をなくした・盗まれたときは、管理者の画面で、そのカメラのパスワードを変える（保持しているログインも使えなくなる）。

## 2026-12-22 の更新を入れる手順

表の変更は、既存のマイグレーション（`2026_09_28_*`）に組み込んである。データベースを作り直すので、**いまあるデータはすべて消える**。残したいデータがある環境では、この手順は使えない（列を足す・IDm を移し替えるマイグレーションを、別に用意する）。

1. コードを入れ替える。前に分けて渡した `database/migrations/2026_12_22_00000*.php` の5つがあれば消す（残っていると、同じ列や表を2回作ろうとして止まる）。
2. `.env` に `DB_CONNECT_TIMEOUT=3` を足す。回数制限を `.env` で変えているなら、名前が変わったものを直す。

   | 前の名前 | 新しい名前 |
   | --- | --- |
   | `RATE_LIMIT_REMOTE_IDENTIFY_IP` | `RATE_LIMIT_REMOTE_IDENTIFY_LINK`・`RATE_LIMIT_REMOTE_IDENTIFY_SESSION` |
   | `RATE_LIMIT_REMOTE_CHECKIN` | `RATE_LIMIT_REMOTE_CHECKIN_LINK`・`RATE_LIMIT_REMOTE_CHECKIN_SESSION` |

3. `npm ci && npm run build`（受付の画面の JavaScript が変わっている）
4. `php artisan optimize:clear`
5. `php artisan migrate:fresh --seed`（使う Seeder に合わせる）
6. `php artisan cache:clear`（下の「作り直したら、キャッシュも消す」）
7. キューのワーカーを動かしているなら `php artisan queue:restart`
8. 開いたままの受付の画面を読み込み直し、入校証・顔認証で1人ずつ受け付けられることを確かめる。

### 同じ日の2回目の更新（一意制約・セッションの暗号化など）

上の手順のうち、1〜8 をもう一度する（`2026_09_28_000010_create_match_logs_table.php` に一意制約を足したので、作り直しがいる）。`.env` は、次のように変える。

| 変えるもの | 理由 |
| --- | --- |
| `SESSION_ENCRYPT=true` | セッションの中の氏名・IDm を暗号化する。変えたときは、全員がログインし直しになる |
| `ADMIN_ALLOWED_IPS=`（学内の範囲） | 見本を空にした。本番で空のままだと、管理者の画面はだれも開けない |
| `CHECKIN_CARD_ONLY_NEEDS_REVIEW` を消す | 使わなくなった |

管理者とカメラのログインIDは、半角英数字・`-`・`_` だけになった。`@` や `.` を使っているログインIDでは、ログインできなくなるので、先に変えておく。

### 2026-12-23 の更新（大きなフォーム・削除の制限など）

外部キーが変わっている（`2026_09_28_000010`・`000012`・`000014`・`000016`）ので、データベースを作り直す。`.env` の変更と `npm run build` はいらない。

1. コードを入れ替える。
2. `php.ini` に `max_input_vars = 5000` を入れて、PHP を再起動する（上の「PHP：`max_input_vars`」）。
3. `php artisan optimize:clear`
4. `php artisan migrate:fresh --seed`（使う Seeder に合わせる）
5. `php artisan cache:clear`
6. キューのワーカーを動かしているなら `php artisan queue:restart`
7. 開いたままの管理画面を読み込み直す（前の画面には最後の印がないので、保存すると「途中で切れていた」と断られる）。

### 2026-12-23 の2回目の更新（受講の期間など）

受講の表（`2026_09_28_000013`）に開始日と終了日を足し、生徒の外部キー（`000010`・`000012`）を変えたので、データベースを作り直す。上の「2026-12-23 の更新」の 1・3〜7 をもう一度する（`.env`・`php.ini` の変更と `npm run build` はいらない）。

### 2026-12-24 の更新（クラスごとの時間割・似ている卒業生の夜の集計など）

表と列が増えている。どれも**既存のマイグレーションに組み込んである**ので、もう動いているデータベースでは、`php artisan migrate` をしても「Nothing to migrate」と出るだけで、足されない。足さないまま新しいコードを動かすと、授業の画面などがエラーになる。A か B のどちらかをする。

| ファイル | 増えたもの |
| --- | --- |
| `2026_09_28_000006` | 表 `past_classes` |
| `2026_09_28_000007` | `subjects.rooms_by_class` |
| `2026_09_28_000014` | `attendances.conflict_at`・表 `past_year_trends` |
| `2026_09_28_000016` | `match_logs.device_hash`（前に渡した `2026_09_28_000017_add_device_hash_to_match_logs_table.php` は、ここに入れたので消す。もう動かしてあれば、列はそのままでよい） |

1. コードを入れ替えて、`2026_09_28_000017_add_device_hash_to_match_logs_table.php` が残っていれば消す。
2. `npm ci && npm run build`（受付の画面の JavaScript が変わっている）
3. `php artisan optimize:clear`
4. データベースを、A か B で新しくする。
   - **A. 作り直す（いまあるデータはすべて消える）**：`php artisan migrate:fresh --seed`（使う Seeder に合わせる）→ `php artisan cache:clear`
   - **B. データを残す**：控えを取ってから、下の SQL を1回だけ動かす。
5. `php artisan attendance:past-trends`（終わった年度の推移を、はじめの1回だけ手で数える。終わるまで、生徒の分析の「推移が似ている卒業生・退学生」には、数えていない年度の生徒が出ない。授業のない時間に動かす）
6. キューのワーカーを動かしているなら `php artisan queue:restart`
7. 開いたままの受付の画面を読み込み直す。

B の SQL（MariaDB・MySQL）。12/23 の2回目の更新まで入れてあるデータベースに足す分。12/24 の途中の版を入れていて、もう入っているものは、その文を飛ばす（`SHOW COLUMNS FROM subjects` などで確かめる）。

```sql
ALTER TABLE subjects ADD COLUMN rooms_by_class TINYINT(1) NOT NULL DEFAULT 1 AFTER grade;
ALTER TABLE attendances ADD COLUMN conflict_at TIMESTAMP(3) NULL AFTER client_captured_at;
-- 2026_09_28_000017 を動かしていないときだけ：ALTER TABLE match_logs ADD COLUMN device_hash CHAR(64) NULL AFTER user_agent;

CREATE TABLE past_classes (
  enrollment_id BIGINT UNSIGNED NOT NULL,
  school_class_id BIGINT UNSIGNED NOT NULL,
  attend_number VARCHAR(20) NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  PRIMARY KEY (enrollment_id, ends_on),
  CONSTRAINT past_classes_enrollment_id_foreign FOREIGN KEY (enrollment_id) REFERENCES enrollments (id) ON DELETE CASCADE,
  CONSTRAINT past_classes_school_class_id_foreign FOREIGN KEY (school_class_id) REFERENCES school_classes (id) ON DELETE RESTRICT
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE past_year_trends (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  academic_year_id BIGINT UNSIGNED NOT NULL,
  grade TINYINT UNSIGNED NOT NULL,
  source VARCHAR(100) NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  built_at TIMESTAMP NOT NULL,
  UNIQUE KEY past_year_trends_academic_year_id_grade_unique (academic_year_id, grade),
  CONSTRAINT past_year_trends_academic_year_id_foreign FOREIGN KEY (academic_year_id) REFERENCES academic_years (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### 2026-12-24 の2回目の更新（レビューの指摘の修正）

`checkin_embeddings.embedding` を空にできるようにした（`2026_09_28_000010` に組み込んである）ので、データベースを作り直す。`npm run build` はいらない。

1. コードを入れ替える（`composer.lock` も。前のものは npm の中身になっていて、`composer install` ができなかった）。前に分けて渡した `2026_12_24_000001_make_checkin_embeddings_embedding_nullable.php` があれば消す。
2. `composer install`（本番では `--no-dev --optimize-autoloader` を付ける）
3. サーバーの設定を変える：受付用のプール・APCu・`CACHE_LIMITER=redis`・cron のユーザー（どれも、上の「必ず設定するもの」）。
4. `php artisan optimize:clear`
5. データベースを、A か B で新しくする。しないままだと、1人の生徒の受付が21回目になったときに、エラーになる。
   - **A. 作り直す（いまあるデータはすべて消える）**：`php artisan migrate:fresh --seed`（使う Seeder に合わせる）→ `php artisan cache:clear`
   - **B. データを残す**：`ALTER TABLE checkin_embeddings MODIFY embedding TEXT NULL;` を1回だけ動かす（分けて渡したマイグレーションをもう動かしてあれば、いらない）。
6. PHP-FPM を再起動する。キューのワーカーを動かしているなら `php artisan queue:restart`
7. 監査ログに書けることを確かめる：受付を1回して、`storage/logs/checkin-*.log` の持ち主が、PHP-FPM のユーザーであること。
8. 先生・管理者・カメラのいつもの端末で、一度ログインし直す（上の「出席・ログインの回数制限で、止まってしまったとき」）。

使い回しの確認に使った古い特徴量（生徒ごとに新しい20件より前）は、その生徒が受け付けるたびに100件ずつ消える。受け付けない生徒の分も、これまでどおり、保持期間が過ぎれば行ごと消える。

### 2026-12-24 の3回目の更新（回数制限・カメラのログインなど）

データベースと JavaScript の変更はない（`migrate`・`migrate:fresh`・`npm run build` はいらない）。2回目の更新をまだ入れていなければ、先に上の手順の 3〜5 をする。

1. PHP が 8.5 であることを確かめる（`php -v`）。`composer.json` を `^8.5` にしたので、8.4 では `composer install` が止まる。
2. コードを入れ替える（`composer.json` と `composer.lock` は、必ず両方）。
3. `composer install`（本番では `--no-dev --optimize-autoloader` を付ける。パッケージの版は変わらない）
4. nginx に `limit_req` を足す（上の「nginx：出席URLとログイン画面の、送り過ぎを止める」）。
5. `php artisan optimize:clear`
6. PHP-FPM を再起動する。キューのワーカーを動かしているなら `php artisan queue:restart`
7. **教室のカメラを、1台ずつログアウトして、ログインし直す**（画面の「未送信」が0件のときに。ログアウトすると、端末にためた受付は消える）。ログイン状態は、ログインしたときから保持するので、前からログインしているカメラには効かない。
8. 出席URLのブラウザの見分けは、次に出席できたときから効く。

### 2026-12-24 の4回目の更新（時間割の期間・カメラの見守り・出席URLの整理券）

表に列を足した（`2026_09_28_000004`・`2026_09_28_000007` に組み込んである）。JavaScript も変わったので、`npm run build` がいる。

1. コードを入れ替える。いらなくなった次の4つは消す：`app/Services/Checkin/RemoteLimitRelief.php`・`app/Services/Checkin/KnownStudentBrowser.php`・`app/Http/Controllers/Admin/RemoteLinkController.php`・`resources/views/admin/remote-links/index.blade.php`。
2. `.env` に `REMOTE_TICKET_SECRET` を足し、nginx の設定を入れ替え、出席URLのプールを足す（上の「nginx：出席URLとログイン画面の、送り過ぎを止める」）。前の `location ^~ /remote/` と `limit_req_zone … zone=remote:10m` は消す。
3. `npm run build`
4. `php artisan optimize:clear`（本番では、続けて `php artisan optimize`）
5. データベースを、A か B で新しくする。
   - **A. 作り直す（いまあるデータはすべて消える）**：`php artisan migrate:fresh --seed`（使う Seeder に合わせる）→ `php artisan cache:clear`
   - **B. データを残す**：下の SQL を1回だけ動かす。
6. PHP-FPM を再起動する。キューのワーカーを動かしているなら `php artisan queue:restart`
7. 整理券の確認（上の節の 4.）をする。出席URLの画面を開いたままの生徒がいれば、開き直してもらう。
8. 教室のカメラの画面は、1分以内に自動で新しくなる。管理者のカメラ一覧で、全部の「最後の通信」に時刻が出ることを確かめる。

```sql
ALTER TABLE subject_schedules
  ADD starts_on DATE NOT NULL DEFAULT '1970-01-01' AFTER period_end,
  ADD ends_on DATE NOT NULL DEFAULT '9999-12-31' AFTER starts_on,
  ADD UNIQUE KEY subject_schedules_subject_id_day_of_week_ends_on_unique (subject_id, day_of_week, ends_on),
  DROP INDEX subject_schedules_subject_id_day_of_week_unique;
ALTER TABLE cameras
  ADD last_seen_at TIMESTAMP NULL AFTER paused_at,
  ADD pending_count SMALLINT UNSIGNED NULL AFTER last_seen_at;
```

この更新より前に、年度の途中で時間割を変えてあった授業は、いまの時間割が年度の最初からのものになっている。授業の編集画面で、いちど前の曜日・時限に戻して「この時間割になる日」を空で保存し、もう一度いまの曜日・時限にして、実際に変わった日を入れて保存する。

### 本番に入れたあとは、表の変更を別のマイグレーションにする

既存のマイグレーションに書き足すのは、作り直してよい開発の間だけにする。Laravel は、一度動かしたマイグレーションのファイル名を `migrations` の表に覚えていて、同じファイルは二度と動かさない。本番のデータベースができたあとで書き足すと、上の B のように、手で SQL を動かさないと列が足されない。

1. `php artisan make:migration add_○○_to_△△_table` で新しいファイルを作り、足す列だけを書く（いまある `2026_09_28_*` は、もう変えない）。
2. 足す列は、`nullable()` か `default()` を付ける（もうある行に入れる値を決めておく）。
3. 本番の控えから作った別のデータベースで、先に試す。
4. 本番では、控えを取り、授業のない時間に、コードを入れ替えてから `php artisan migrate --force`。`migrate:fresh` は、本番では使わない（データがすべて消える）。

### 作り直したら、キャッシュも消す

`migrate:fresh` のあとは、毎回 `php artisan cache:clear` をする。時間割や照合の索引のキャッシュは、データベースにある「版」の番号で新しいか古いかを見分けている。作り直すと番号が 1 に戻るので、消さないと、前のデータで作ったキャッシュが使われて、教室のカメラに前の授業が出ることがある。

顔写真のファイル（`storage` の中）は `migrate:fresh` では消えない。新しい写真を登録すると、前の写真は、そのあとの `records:prune`（1日1回）で消える。すぐに消したいときは、手で消す。

## 年度更新と、卒業・退学する生徒、続けない教師

年度が終わる前に年度更新をしても、その年度の最終日までは、残りの授業をこれまでどおりできる。

| だれ | 最終日まで | 次の日から |
| --- | --- | --- |
| 卒業する生徒・個別調整で「退学」にした生徒 | 出席の受付ができる | 照合の対象から外れ、入校証も使用停止になる |
| 「教師コピー」のチェックを外した教師 | ログインできる | ログインできない（ログイン中でも、次の操作でログアウトになる） |

- 生徒を停止するのは、次の日の `roster:year-end`（3:00）。cron がない環境では、授業の時間帯の外で、だれかが画面を開いたときに動く。教師は、`roster:year-end` を待たずに、次の日の 0 時からログインできなくなる。
- 生徒を停止した日時は、動いた時刻ではなく、最終日の次の日の 0 時になる。顔写真を残す日数も、そこから数える。
- 年度が終わったあとの年度更新では、どちらも、登録するとすぐに停止する。
- 最終日より前に退学する生徒は、年度更新の前に、生徒の編集画面の「休学・退学」で登録する（すぐに停止する）。年度更新のあとは、「照合の対象にする」のチェックを外す（入校証は、入校証の画面で停止する）。
- 管理者が「照合の対象にする」「ログイン可」を変えたときは、そちらを優先する（あとから自動で変えない）。

## 年度の途中で、受講を始める・やめる生徒

編入生や、選択授業を変えた生徒には、授業ごとに「受講の期間」がある。期間の外の授業は、欠席に数えず、出席一覧にも出さず、受付もしない。

| したこと | もう出欠を取り始めている授業（きのうまでに1件でも記録がある） | まだ取っていない授業 |
| --- | --- | --- |
| 受講する授業に足した（生徒・授業・クラスの画面、一斉追加） | 今日から受講 | 年度の最初から受講 |
| 受講する授業から外した | きのうまで受講（それまでの出欠は、表にも出席率にも残る） | 最初から受講していなかったことになる |

- 受講の開始日は、授業の編集の「生徒入力」の表で、生徒ごとに変えられる（空なら年度の最初から）。登録が遅れたときや、来週から受けるときは、ここに日付を入れる。
- まちがって登録した生徒は、授業の編集でチェックを外し、「登録の間違いとして、最初から受講していなかったことにする」にチェックを付けて保存する。付けないと、きのうまでの授業が欠席に数えられたままになる。
- まちがって外した生徒は、その日のうちに戻せば、もとの期間に戻る。日があいてから戻すと、あいていた間は受講していなかったことになる（受けていたなら、受講の開始日を直す）。
- 授業の編集の画面を開いている間に、ほかの画面から受講生が変わったときは、保存しないで知らせる。表はいまの受講生に合わせてあるので、確かめてから、もう一度保存する。
- 生徒・クラスの編集の画面は、その画面で変えた授業だけを反映する。画面を開いている間に、ほかの画面で足した・外した授業は、そのままにして、保存のあとのメッセージで知らせる。

## 年度の途中で、クラスを替える生徒

生徒の編集画面でクラスを選び直すと、「このクラスになった日」の欄が出る。その前の日までの出欠は、前のクラスで判定する（前のクラスだけ休講だった日を欠席に数えない。前の担任の出席状況の表にも残り、直せる）。

| 「このクラスになった日」 | 使うとき |
| --- | --- |
| 今日（もう出欠を取り始めているときの初期値） | 今日からクラスが替わる |
| 過去の日付 | 登録が遅れたとき |
| 空（まだ出欠を取っていないときの初期値） | クラスの入力を間違えていたとき。年度の最初から、新しいクラスだったことになる |

- 日付だけを、あとから直すこともできる（クラスはそのままで、日付を変えて保存する）。先の日付は入れられないので、替わる日になってから変える。
- 受講する授業は、クラスと一緒には変わらない。クラスごとに授業が分かれているときは、同じ画面の「受講する授業」も変える。
- 分析のクラスの画面は、いまのクラスの生徒で集計する（替わった生徒の分は、新しいクラスのほうに入る）。
- 年度の途中までいた生徒がいるクラスは、削除できない。

## 年度の途中で、時間割（曜日・時限）を変える授業

授業の編集画面の「時間割入力」で曜日・時限を変えると、「この時間割になる日」の欄が出る。その前の日までの授業・出席率・登校時間は、前の時間割で判定する（過去の出席率は変わらない）。

| 「この時間割になる日」 | 使うとき |
| --- | --- |
| 今日（きのうまでの出欠があるときの初期値） | 今日から変わる |
| 明日（今日の出欠を、もう取っているときの初期値） | 次の授業から変わる |
| 過去の日付 | 登録が遅れたとき |
| 空（まだ出欠を取っていないときの初期値） | 曜日・時限の入力を間違えていたとき。年度の最初から、この時間割だったことになる |

- 選べるのは、明日まで。それより先の変更は、変わる前の日（放課後や休みの日）に保存する。
- 日付だけを、あとから直すこともできる。前の時間割は、同じ欄の下と、授業の詳細に出る。
- 教室・担当教師だけを変えたときは、期間を分けない（その時間割の期間の全部に反映する。出席率には関係しない）。
- 1日だけの変更は、時間割ではなく「スケジュール」の授業変更・変則授業で登録する。

## 教室のカメラが止まったとき

教室のパソコンは、画面を開いている間、1分ごとに通信してくる。授業の受付時間の中で、5分を超えて通信がないカメラと、未送信の受付が残ったまま止まっているカメラは、管理者のどの画面でも、上に「通信が止まっているカメラが○台あります」と出る（`config/school.php` の `camera_silent_after_seconds`）。

- パソコンの電源・スリープ・Wi-Fi を確かめて、カメラの画面を開き直す。端末にためた受付は、つながれば自動で送られる。
- 未送信の受付は、かざしてから6時間以内で、その日のうちに送らないと記録できない。間に合わなかった分は、その端末の「記録されなかった受付」を見て、出席一覧で直す。
- 授業のない教室・授業のない日・放課後のカメラは、切ってあっても出さない。使わないカメラは、編集画面の「ログインできる」を外す。

## 生徒・教師・カメラ・入校証・教室を使わなくなったとき

記録が残っているものは削除できない（だれが・どこで記録したかが、わからなくなるため。データベースの外部キーでも断る）。削除できるのは、間違えて登録して、まだ一度も使っていないものだけ。

| もの | 使わないようにする方法 | 削除できない記録 |
| --- | --- | --- |
| 生徒 | 編集画面の「照合の対象にする」を外す | 出席の記録、出欠の変更、入校証のタッチ（90日で消える）、照合ログ（365日で消える） |
| 教師 | 編集画面の「ログイン可」を外す | 出欠の登録・変更、受付、照合ログ、入校証のタッチ、発行した出席URL |
| カメラ | 編集画面の「ログインできる」を外す。パソコンを取り替えたときは、同じカメラのパスワードを変えて使う | 出席の記録、照合ログ、入校証のタッチ |
| 入校証 | 編集画面の「有効かどうか」を外す | 入校証のタッチ（90日で消えるので、そのあとなら削除できる） |

教室は、今年度とこれからの年度の、授業の時間割・ホームルーム・生徒ごとの教室のどれかで使っていれば、削除できない（件数を出して断る）。別の教室に変えてから削除する。終わった年度でだけ使っていた教室は削除できる（過去のカレンダーに教室名が出なくなるだけで、出欠の記録と出席率は変わらない）。

## 「入校証のみ」の受付

入校証だけで記録した出席には、出席一覧と担任のクラスの表で「入校証」の印が付く（IDm は読み取れば複製できるので、顔を確かめた記録と見分けるため）。「要確認」にはならない。遅れて届いた打刻や、出席・遅刻の境目の打刻なら、ほかの受付と同じく「要確認」も付く。

## 「要確認」になる打刻

出席一覧・担任のクラスの表の「要確認」に、マウスを乗せると理由が出る。出欠は自動では変えないので、違っていれば表で直して「反映」し、合っていれば「確認済みにする」を押す。

- 回線が切れていて、あとから届いた打刻（端末の時刻で判定した、出席・遅刻の境目の打刻も）
- 手動で付けた出欠と食い違う打刻が、あとから届いた
- 記録した打刻より先の打刻が、あとから届いて、出席・遅刻が食い違う（例：8:55 にかざした分が端末にたまり、9:05 に別の端末でかざし直した分が「遅刻」で先に記録された）
- 出席URLで、同じ端末からほかの生徒の出席も記録された
- 出席URLで、同じ回線からキーワードの間違いが続いている間（10分間に100回を超えた）に、はじめてのブラウザで記録した

## 受付の監査ログ（`storage/logs/checkin-*.log`）

照合ログに残らない受付を調べるときに見る。`request_id` は、端末の「記録されなかった受付」と同じ値。

| 記録 | 意味 |
| --- | --- |
| `checkin.refused` | 受付時間の外・受講者でない・一時停止中・期限切れ（`expired`）などで、記録しなかった受付 |
| `checkin.request_id_conflict` | 同じ `request_id` が、別の中身で送られた（409） |
| `checkin.challenge_failed` | 使い捨ての値の確認が合わなかった |
| `checkin.challenge_limit_reached` | 使い捨ての値を発行できる数の上限に届いた。続くなら、端末の回線か保存の問題を疑う |
| `checkin.remote_rejected` | 出席URLで断った受付 |

監査ログに書けないとき（権限がない・ディスクがいっぱい）も、受付は止めない。書けなかった分は、PHP の `error_log`（`php.ini` で決めた場所。決めていなければ、Web サーバーのエラーログ）に「受付の監査ログに書けませんでした」で始まる行で残るので、続けて出ていたら、`storage/logs` の持ち主を確かめる（上の「cron」）。
