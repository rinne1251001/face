<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 出席URL（生徒が自分の端末で出席を記録するための、授業の1コマ＝授業・日付・時限 に1本の共通の URL。App\Models\RemoteLink）
        //   URL は /remote/{token}。先生が発行して、授業の連絡などで生徒に知らせる
        //   生徒は、学籍番号とキーワードを入れてから、顔認証（その学籍番号の生徒の顔とだけ比べる）で記録する
        //   受付時間（opens_at 〜 closes_at）は、教室のカメラの受付時間とは別に、先生が決める。受付時間の中は出席（遅刻にしない）
        Schema::create('remote_links', function (Blueprint $table): void {
            $table->id();
            // URL に入れる乱数（RemoteLink::newToken()。推測されないように 40 文字。連番の id は URL に出さない）
            $table->string('token', 40)->unique();
            // 授業を消すと、その授業の出席URLも消える（出席の記録の remote_link_id は null に戻る）
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedTinyInteger('period');
            // 受付時間（その日の時刻。'09:00:00' の形）
            $table->time('opens_at');
            $table->time('closes_at');
            // 生徒が入れるキーワード（授業の中で先生が伝える。比べるときは、全角・半角と大文字・小文字をそろえる。RemoteLink::keywordMatches()）
            $table->string('keyword', 50);
            // 発行した（最後に変えた）先生。出席URLを発行した先生は削除できない
            $table->foreignId('teacher_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();

            // 1コマに1本（同じ授業・日付・時限の出席URLは作れない）
            $table->unique(['subject_id', 'date', 'period']);
            // 一覧（新しい日付から）
            $table->index(['date', 'period']);
        });

        // 照合ログ：出席URLでの照合か（remote_link_id）と、送ってきた端末の IP アドレス・ブラウザ・目印（監査のため。出席URLのときだけ入れる）
        //   照合ログといっしょに、retention.match_logs_days 日たったら消える
        Schema::table('match_logs', function (Blueprint $table): void {
            $table->foreignId('remote_link_id')->nullable()->after('camera_id')->constrained('remote_links')->nullOnDelete();
            $table->string('ip_address', 45)->nullable()->after('remote_link_id');
            $table->string('user_agent', 255)->nullable()->after('ip_address'); // 長いものは、先頭の 255 文字だけ
            // 照合した端末の目印（RemoteCheckinRequest::clientInfo()）
            //   ブラウザが localStorage に持つ乱数（端末ID）を、出席URLごとに HMAC にしたもの（端末ID そのものは残さない）
            //   出席URLごとに値が変わるので、ほかの授業の記録と突き合わせて、生徒の端末を追いかけることはできない
            //   同じ出席URLで、同じ端末からほかの生徒も記録したら、どちらの出席にも「要確認」を付ける（RemoteCheckinController）
            $table->char('device_hash', 64)->nullable()->after('user_agent');
        });

        // 使い捨ての値：出席URLで発行した値（その出席URLでしか使えない）
        Schema::table('checkin_challenges', function (Blueprint $table): void {
            $table->foreignId('remote_link_id')->nullable()->after('teacher_id')->constrained('remote_links')->cascadeOnDelete();
            // まだ使われていない値を、出席URL・セッションごとに数えるとき（ChallengeIssuer::issue()）
            $table->index(['remote_link_id', 'login_key', 'request_id', 'expires_at'], 'checkin_challenges_remote_unused_index');
        });

        // 出席の記録：出席URLで記録した（どの出席URLか。カメラ・先生の受付・手動の記録なら null）
        Schema::table('attendances', function (Blueprint $table): void {
            $table->foreignId('remote_link_id')->nullable()->after('recorded_by_teacher_id')->constrained('remote_links')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('remote_link_id');
        });
        // MySQL・MariaDB では、外部キーが使っている索引は先に消せないので、外部キー → 索引 → 列 の順に消す
        Schema::table('checkin_challenges', function (Blueprint $table): void {
            $table->dropForeign(['remote_link_id']);
            $table->dropIndex('checkin_challenges_remote_unused_index');
            $table->dropColumn('remote_link_id');
        });
        Schema::table('match_logs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('remote_link_id');
            $table->dropColumn(['ip_address', 'user_agent', 'device_hash']);
        });
        Schema::dropIfExists('remote_links');
    }
};
