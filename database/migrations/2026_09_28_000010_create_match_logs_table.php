<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_logs', function (Blueprint $table): void {
            $table->id();
            // 端末が送る冪等キー（同じ受付の再送で照合ログを増やさない。管理者の照合テストなどは null）
            $table->uuid('request_id')->nullable()->unique();
            $table->foreignId('student_id')->nullable()->constrained('students')->restrictOnDelete(); // 最も近かった人物（照合ログがある生徒は削除できない）
            // 2番目に近かった人物（margin は、最も近かった人物との類似度の差。そっくり一覧で「誰と誰が間違われたか」に使う）
            $table->foreignId('second_student_id')->nullable()->constrained('students')->nullOnDelete();
            // 1位と2位の生徒の組み合わせ（小さいID-大きいID。2位がいなければ「1位-」。保存するときに MatchLog::pairKeyOf() が入れる）
            // そっくり一覧で「同じ2人が何回間違われたか」を、自己結合ではなく索引で数えるため
            $table->string('pair_key', 41)->nullable();
            $table->float('similarity')->nullable();
            $table->float('margin')->nullable();
            $table->decimal('real_score', 3, 2)->nullable(); // なりすまし対策：本物の顔らしさ（Human の antispoof。0〜1）
            $table->decimal('live_score', 3, 2)->nullable(); // なりすまし対策：生きた顔らしさ（Human の liveness。0〜1）
            $table->boolean('spoof')->default(false); // なりすまし対策で断った照合（照合はしていないので、similarity・margin は空）
            $table->boolean('replay')->default(false); // 前に送られた特徴量の使い回しとして断った照合（App\Services\Face\ReplayGuard）
            $table->boolean('accepted');
            $table->string('model_version', 50);
            // 先生の受付の画面なら、その先生（照合ログがある先生・カメラは削除できない）
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->restrictOnDelete();
            // 教室のカメラの受付なら、そのカメラ（先生の受付・管理者の照合テストなら null）
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->restrictOnDelete();
            // どの送信の結果か（App\Actions\Checkin\MatchFace）
            //   同じ request_id の再送として前の結果を返すのは、特徴量と使い捨ての値が最初の送信と同じときだけにする
            //   （古い request_id に別の特徴量を付けて送り直し、照合を飛ばして出席にするのを防ぐ）
            //   fingerprint     … 正規化した特徴量の HMAC（App\Services\Face\ReplayGuard::fingerprint()。特徴量そのものは残さない）
            //                     管理者の照合テスト（request_id が null）では null
            //   challenge_nonce … その受付で使った使い捨ての値（使わない設定なら null）
            $table->char('fingerprint', 64)->nullable();
            $table->string('challenge_nonce', 64)->nullable();
            // 顔を写した（入校証をかざした）時刻（あとから届いた受付でも、実際に起きた時刻がわかるように。created_at はサーバーに届いた時刻）
            //   captured_at … 判定に使った時刻（App\Services\Checkin\OccurredAt の at。出席の記録の checked_at と同じ）
            //   time_source … captured_at が、どの時刻か（server / client / client_delayed。出席の記録の time_source と同じ）
            //   管理者の照合テストは、どちらも null
            $table->timestamp('captured_at', 3)->nullable();
            $table->string('time_source', 20)->nullable();
            $table->timestamp('created_at')->useCurrent();

            // 照合ログの一覧（新しい順）。同じ時刻なら id の大きいほうが先
            $table->index(['created_at', 'id']);
            // そっくり一覧：同じ組み合わせの照合を数える／件数（類似度・margin の範囲）を数える
            $table->index(['pair_key', 'created_at', 'id'], 'match_logs_pair_key_index');
            $table->index(['similarity', 'margin'], 'match_logs_similarity_margin_index');
            // 顔写真の一覧の「成功率」（生徒ごとに、なりすましを除いた照合のうち、本人と認めた割合）を、表を読まずに索引だけで数える
            $table->index(['student_id', 'spoof', 'accepted'], 'match_logs_student_success_index');
        });

        // 受付ごとにサーバーが発行する使い捨ての値と、求める動作（App\Services\Checkin\ChallengeIssuer）
        //   発行したカメラ（または先生）だけが使える。使ったときに request_id を入れる（同じ request_id の再送は通す）
        Schema::create('checkin_challenges', function (Blueprint $table): void {
            $table->id();
            $table->string('nonce', 64)->unique();
            $table->string('action', 20); // turn_left / turn_right / nod（config/school.php の checkin.challenge.actions）
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->cascadeOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->cascadeOnDelete();
            // 発行したログインの目印（ChallengeIssuer::loginKey()。セッションに入れた乱数。ログインし直すと変わる）
            //   まだ使われていない値を、ログインごとに数える・ログアウトのときに失効させる
            $table->char('login_key', 32)->nullable();
            // どの補充で発行したか（端末が作る冪等キー。ChallengeIssuer::issue()）
            //   同じ batch_id で送り直されたら、新しく発行せずに同じ値を返す（返事が失われても、使われない値が枠を占めないように）
            //   探すときは、ログインごとの索引（下の checkin_challenges_*_unused_index）で絞ってから比べるので、索引は付けない
            //   出席URLで発行した値は null（1つずつ発行するので、補充がない）
            $table->uuid('batch_id')->nullable();
            // NOT NULL の時刻は dateTime にする（MySQL の explicit_defaults_for_timestamp が OFF だと、
            // NOT NULL の timestamp に既定値が自動で付き、2つ目以降は '0000-00-00' になって作れない）
            $table->dateTime('issued_at', 3);
            $table->dateTime('expires_at', 3);
            $table->uuid('request_id')->nullable(); // 使った受付（null ならまだ使っていない）
            $table->timestamp('used_at', 3)->nullable();
            $table->index('expires_at'); // 期限切れを消すとき
            // ログインごとの「まだ使われていない値」を数える・失効させるとき（ChallengeIssuer::issue()・revokeLogin()）
            //   where camera_id = ? and teacher_id is null and login_key = ? and request_id is null and expires_at > ?
            //   外部キーの索引（camera_id だけ）では、使い終わった値（保持期間の7日分）や、ほかのログインの分まで読んでしまう
            $table->index(['camera_id', 'login_key', 'request_id', 'expires_at'], 'checkin_challenges_camera_unused_index');
            $table->index(['teacher_id', 'login_key', 'request_id', 'expires_at'], 'checkin_challenges_teacher_unused_index');
        });

        // 受付で送られた特徴量（使い回しの検知だけに使う。App\Services\Face\ReplayGuard）
        //   特徴量は face_samples と同じく暗号化して保存する（App\Casts\EncryptedVector）
        //   config/face.php の replay.window_days を過ぎたら 1日1回消す（config/school.php の retention.prune）
        Schema::create('checkin_embeddings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete(); // この特徴量で照合した相手の生徒
            $table->foreignId('match_log_id')->nullable()->constrained('match_logs')->nullOnDelete();
            $table->uuid('request_id');
            // 比べるのは、生徒ごとに新しい max_compare 件だけなので、それより古い分は特徴量を消して（null）、下の fingerprint だけを残す（ReplayGuard::forgetOldEmbeddings()）
            $table->text('embedding')->nullable();
            // 正規化した特徴量の HMAC（鍵は生体データ用の鍵 FACE_DATA_KEY から作る。空なら APP_KEY。App\Services\Face\FaceDataEncrypter）
            // まったく同じ値の送り直しを、復号せずに索引で見つける
            $table->char('fingerprint', 64);
            $table->string('model_version', 50);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['student_id', 'created_at']);
            // 同じ生徒の同じ特徴量は1回だけ（別の request_id で同時に送られても、あとから書いたほうが一意制約違反になり、使い回しとして断る。MatchFace）
            $table->unique(['student_id', 'fingerprint']);
            $table->index('created_at');
        });

        // 照合ログの日ごとの集計（App\Services\Face\MatchLogStats）
        //   顔写真の一覧の成功率と、そっくり一覧の件数・回数を、開くたびに1年分の照合ログから数え直さないため
        //   終わった日の分だけを入れる（今日の分は match_logs から数える）
        //   数え直せる値なので、消えても困らない（php artisan match-logs:aggregate --fresh で作り直せる）

        // 生徒ごと：その日の照合の回数と、本人と認めた回数（なりすましで断った照合は数えない）
        Schema::create('match_log_daily_students', function (Blueprint $table): void {
            $table->date('date');
            $table->foreignId('student_id')->constrained()->cascadeOnDelete(); // 生徒を消すと、照合ログの student_id は null になって数えなくなるので、集計も消す
            $table->unsignedInteger('total');
            $table->unsignedInteger('accepted');
            $table->primary(['student_id', 'date']);
            $table->index('date'); // 保持期間を過ぎた行を消すとき
        });

        // 組み合わせごと：その日のそっくりの照合の回数（high … 差が小さい ／ low … 類似度がしきい値より低い）
        //   pair_key は match_logs.pair_key（1位と2位が入れ替わっても同じ値。ない照合は空文字）
        //   ①と②の生徒の選択肢にも使うので、だれが1位だったか（first_id）ごとに分ける
        Schema::create('match_log_daily_pairs', function (Blueprint $table): void {
            $table->id();
            $table->date('date');
            $table->string('pair_key', 41);
            $table->foreignId('first_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('second_id')->nullable()->constrained('students')->nullOnDelete();
            $table->unsignedInteger('high');
            $table->unsignedInteger('low');
            $table->index('date');
            $table->index(['pair_key', 'date']);
        });

        // どの日まで集計したか（1行だけ）
        //   threshold・margin … 集計したときのしきい値（config/face.php）。変えたら、最初から集計し直す
        Schema::create('match_log_stats_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->date('aggregated_until');
            $table->string('threshold', 20);
            $table->string('margin', 20);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_log_stats_state');
        Schema::dropIfExists('match_log_daily_pairs');
        Schema::dropIfExists('match_log_daily_students');
        Schema::dropIfExists('checkin_embeddings');
        Schema::dropIfExists('checkin_challenges');
        Schema::dropIfExists('match_logs');
    }
};
