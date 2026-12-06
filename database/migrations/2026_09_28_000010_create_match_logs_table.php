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
            $table->float('similarity')->nullable();
            $table->float('margin')->nullable();
            $table->decimal('real_score', 3, 2)->nullable(); // なりすまし対策：本物の顔らしさ（Human の antispoof。0〜1）
            $table->decimal('live_score', 3, 2)->nullable(); // なりすまし対策：生きた顔らしさ（Human の liveness。0〜1）
            $table->boolean('spoof')->default(false); // なりすまし対策で断った照合（照合はしていないので、similarity・margin は空）
            $table->boolean('accepted');
            $table->string('model_version', 50);
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            // 教室のカメラの受付なら、そのカメラ（先生の受付・管理者の照合テストなら null）
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            // 照合ログの一覧（新しい順）。同じ時刻なら id の大きいほうが先
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_logs');
    }
};