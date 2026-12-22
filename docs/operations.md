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
| 3:10 | `records:prune` | 保持期間を過ぎた記録を消す |
| 10分ごと | `faces:lookalikes --if-stale` | 顔が似ている生徒どうしの紐づけを、必要なときだけ計算し直す |

cron を動かせない環境でも、一覧を開いたときや、ふつうのリクエストをきっかけに少しずつ進む。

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

### 作り直したら、キャッシュも消す

`migrate:fresh` のあとは、毎回 `php artisan cache:clear` をする。時間割や照合の索引のキャッシュは、データベースにある「版」の番号で新しいか古いかを見分けている。作り直すと番号が 1 に戻るので、消さないと、前のデータで作ったキャッシュが使われて、教室のカメラに前の授業が出ることがある。

顔写真のファイル（`storage` の中）は `migrate:fresh` では消えない。要らなければ、手で消す。

## 「入校証のみ」の受付

入校証だけで記録した出席は、いつも「要確認」になる（IDm は読み取れば複製できるので、入校証がかざされただけでは本人がいたかわからないため）。先生は出席一覧で確かめて「確認済みにする」を押す。学校の方針で印を付けないなら、`.env` に `CHECKIN_CARD_ONLY_NEEDS_REVIEW=false` を入れる。

## 受付の監査ログ（`storage/logs/checkin-*.log`）

照合ログに残らない受付を調べるときに見る。`request_id` は、端末の「記録されなかった受付」と同じ値。

| 記録 | 意味 |
| --- | --- |
| `checkin.refused` | 受付時間の外・受講者でない・一時停止中・期限切れ（`expired`）などで、記録しなかった受付 |
| `checkin.request_id_conflict` | 同じ `request_id` が、別の中身で送られた（409） |
| `checkin.challenge_failed` | 使い捨ての値の確認が合わなかった |
| `checkin.challenge_limit_reached` | 使い捨ての値を発行できる数の上限に届いた。続くなら、端末の回線か保存の問題を疑う |
| `checkin.remote_rejected` | 出席URLで断った受付 |
