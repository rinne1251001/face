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
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete(); // 最も近かった人物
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
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            // 教室のカメラの受付なら、そのカメラ（先生の受付・管理者の照合テストなら null）
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->nullOnDelete();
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
            // NOT NULL の時刻は dateTime にする（MySQL の explicit_defaults_for_timestamp が OFF だと、
            // NOT NULL の timestamp に既定値が自動で付き、2つ目以降は '0000-00-00' になって作れない）
            $table->dateTime('issued_at', 3);
            $table->dateTime('expires_at', 3);
            $table->uuid('request_id')->nullable(); // 使った受付（null ならまだ使っていない）
            $table->timestamp('used_at', 3)->nullable();
            $table->index('expires_at'); // 期限切れを消すとき
        });

        // 受付で送られた特徴量（使い回しの検知だけに使う。App\Services\Face\ReplayGuard）
        //   特徴量は face_samples と同じく暗号化して保存する（App\Casts\EncryptedVector）
        //   config/face.php の replay.window_days を過ぎたら 1日1回消す（config/school.php の retention.prune）
        Schema::create('checkin_embeddings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete(); // この特徴量で照合した相手の生徒
            $table->foreignId('match_log_id')->nullable()->constrained('match_logs')->nullOnDelete();
            $table->uuid('request_id');
            $table->text('embedding');
            // 正規化した特徴量の HMAC（鍵は APP_KEY から作る）。まったく同じ値の送り直しを、復号せずに索引で見つける
            $table->char('fingerprint', 64);
            $table->string('model_version', 50);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['student_id', 'created_at']);
            $table->index(['student_id', 'fingerprint']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkin_embeddings');
        Schema::dropIfExists('checkin_challenges');
        Schema::dropIfExists('match_logs');
    }
};