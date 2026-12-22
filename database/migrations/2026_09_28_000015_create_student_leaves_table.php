<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 年度の途中の休学・退学（App\Models\StudentLeave）
        //   この期間の生徒は、授業を「受けるはずの生徒」に入れない（欠席に数えない・受付しない・出席一覧に出さない）
        //   type       … leave（休学）／ withdrawal（退学）
        //   start_date … 休学の初日／退学日（この日から授業を受けない）
        //   end_date   … 休学の最終日（未定なら null）。退学はいつも null（その日から先ずっと）
        Schema::create('student_leaves', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('note', 100)->nullable(); // 理由などのメモ（画面に出すだけ）
            $table->timestamps();

            // 生徒ごとに期間を探す（受付・出席一覧・集計）
            $table->index(['student_id', 'start_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_leaves');
    }
};
