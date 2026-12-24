# 運用の手順書

本番のサーバーで必ず設定するものと、更新したときの手順をまとめる。設定の意味は、それぞれの設定ファイル（`config/`・`.env.example`）のコメントにも書いてある。

## 必ず設定するもの

### PHP-FPM：`request_terminate_timeout`（必須）

```ini
; /etc/php/8.5/fpm/pool.d/www.conf
request_terminate_timeout = 30s
```

これを設定しないと、データベースなどの返事を待ったまま止まったリクエストが、PHP-FPM のワーカーを持ち続ける。朝の受付で送り直しが重なると、ワーカーが全部ふさがって、学校全体の受付が止まる。

ほかの上限では代わりにならない。それぞれが切るものが違う。

| 設定 | 切るもの |
| --- | --- |
| `CHECKIN_TIME_LIMIT`（10秒） | 受付の、PHP 自身の計算の時間だけ（データベースを待っている時間は数えない） |
| `DB_CONNECT_TIMEOUT`（3秒） | データベースにつなぐときの待ち時間だけ |
| `DB_LOCK_WAIT_TIMEOUT`（5秒） | 行ロックの待ち時間だけ |
| `request_terminate_timeout` | 待ち時間も含めた、リクエスト全体 |

- 返事を返したあとの処理（古い記録の削除・照合の索引の作り直し）は、この時間に数えられない（`request_terminate_timeout_track_finished` の既定が `no` のため。`yes` にしない）。
- 受付だけを別のプールに分けられるなら、受付のプールは `15s` にする。端末は 8 秒で待つのをやめて送り直すので、それより長く動かしても結果は使われない。

確かめ方：`php-fpm -tt 2>&1 | grep request_terminate_timeout` の値が `0s`（上限なし）でないこと。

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

```cron
* * * * * cd /var/www/face && php artisan schedule:run >> /dev/null 2>&1
```

| 時刻 | コマンド | すること |
| --- | --- | --- |
| 0:30 | `match-logs:aggregate` | 照合ログを日ごとに集計する（顔写真の一覧の成功率・そっくり一覧の件数） |
| 1:00 | `attendance:past-trends` | 終わった年度の、生徒ごとの月別の出席率などを数えておく（生徒の分析の「推移が似ている卒業生・退学生」）。まだ数えていない年度と、過去の出席を変えた年度だけ |
| 3:00 | `roster:year-end` | 年度が終わって、卒業・退学した生徒を停止し、続けない教師の「ログイン可」を外す（年度更新で決めておいた日になった人だけ） |
| 3:10 | `records:prune` | 保持期間を過ぎた記録・データベースに行がない顔写真のファイル・期限が切れたキャッシュを消す |
| 10分ごと | `faces:lookalikes --if-stale` | 顔が似ている生徒どうしの紐づけを、必要なときだけ計算し直す |

cron を動かせない環境でも、一覧を開いたときや、ふつうのリクエストをきっかけに少しずつ進む（`roster:year-end`・`records:prune`・`attendance:past-trends` は、同じきっかけで続けて動く。授業の時間帯には動かない）。

- 行がない顔写真のファイルは、置いてから1日たったものだけを消す。`face_samples` に写真の行が1つもないときは、何も消さずに `storage/logs/laravel-*.log` に残す（つなぐデータベースを間違えたときのため）。
- 期限が切れたキャッシュは、動かしたサーバーの分だけを消す。Web サーバーが2台以上なら、それぞれで cron を動かす。
- 「推移が似ている卒業生・退学生」は、画面を開いたときには数えない。過去の年度の編集を許可して直した出欠は、次の日から反映される。すぐに反映したいときや、データベースを直接直したときは、授業のない時間に `php artisan attendance:past-trends --fresh` を動かす。

### 生体データ・入校証の鍵（`FACE_DATA_KEY`）

顔の特徴量・顔写真・入校証の IDm は、この鍵で暗号化している（空なら `APP_KEY`）。**鍵をなくすと、どれも戻せない**。データベースの控えとは別の場所に、鍵も控えておく。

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
- あとから時間割の曜日や時限を変えても、出欠の記録がある日は、担当授業の出席一覧と、担任のクラスの表（出席状況）、分析の「これまでの出席」で、これまでどおり見られる。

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

## 生徒・教師・カメラ・入校証を使わなくなったとき

記録が残っているものは削除できない（だれが・どこで記録したかが、わからなくなるため。データベースの外部キーでも断る）。削除できるのは、間違えて登録して、まだ一度も使っていないものだけ。

| もの | 使わないようにする方法 | 削除できない記録 |
| --- | --- | --- |
| 生徒 | 編集画面の「照合の対象にする」を外す | 出席の記録、出欠の変更、入校証のタッチ（90日で消える）、照合ログ（365日で消える） |
| 教師 | 編集画面の「ログイン可」を外す | 出欠の登録・変更、受付、照合ログ、入校証のタッチ、発行した出席URL |
| カメラ | 編集画面の「ログインできる」を外す。パソコンを取り替えたときは、同じカメラのパスワードを変えて使う | 出席の記録、照合ログ、入校証のタッチ |
| 入校証 | 編集画面の「有効かどうか」を外す | 入校証のタッチ（90日で消えるので、そのあとなら削除できる） |

## 「入校証のみ」の受付

入校証だけで記録した出席には、出席一覧と担任のクラスの表で「入校証」の印が付く（IDm は読み取れば複製できるので、顔を確かめた記録と見分けるため）。「要確認」にはならない。遅れて届いた打刻や、出席・遅刻の境目の打刻なら、ほかの受付と同じく「要確認」も付く。

## 「要確認」になる打刻

出席一覧・担任のクラスの表の「要確認」に、マウスを乗せると理由が出る。出欠は自動では変えないので、違っていれば表で直して「反映」し、合っていれば「確認済みにする」を押す。

- 回線が切れていて、あとから届いた打刻（端末の時刻で判定した、出席・遅刻の境目の打刻も）
- 手動で付けた出欠と食い違う打刻が、あとから届いた
- 記録した打刻より先の打刻が、あとから届いて、出席・遅刻が食い違う（例：8:55 にかざした分が端末にたまり、9:05 に別の端末でかざし直した分が「遅刻」で先に記録された）
- 出席URLで、同じ端末からほかの生徒の出席も記録された

## 受付の監査ログ（`storage/logs/checkin-*.log`）

照合ログに残らない受付を調べるときに見る。`request_id` は、端末の「記録されなかった受付」と同じ値。

| 記録 | 意味 |
| --- | --- |
| `checkin.refused` | 受付時間の外・受講者でない・一時停止中・期限切れ（`expired`）などで、記録しなかった受付 |
| `checkin.request_id_conflict` | 同じ `request_id` が、別の中身で送られた（409） |
| `checkin.challenge_failed` | 使い捨ての値の確認が合わなかった |
| `checkin.challenge_limit_reached` | 使い捨ての値を発行できる数の上限に届いた。続くなら、端末の回線か保存の問題を疑う |
| `checkin.remote_rejected` | 出席URLで断った受付 |
