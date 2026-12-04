<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete(); // 最も近かった人物
            // 2番目に近かった人物（margin は、最も近かった人物との類似度の差。そっくり一覧で「誰と誰が間違われたか」に使う）
            $table->foreignId('second_student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->float('similarity')->nullable();
            $table->float('margin')->nullable();
            $table->boolean('accepted');
            $table->string('model_version', 50);
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            // 教室のカメラの受付なら、そのカメラ（先生の受付・管理者の照合テストなら null）
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_logs');
    }
};