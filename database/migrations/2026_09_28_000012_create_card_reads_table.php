<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 入校証をタッチした記録（タッチするたびに1行増える。保持期間（config/school.php の retention.card_reads_days）を過ぎたら消す）
        Schema::create('card_reads', function (Blueprint $table) {
            $table->id();
            // どのカードか（カードを削除したら記録も消える。ふつうは削除せず is_active を false にする）
            $table->foreignId('student_card_id')->constrained()->cascadeOnDelete();
            // タッチした時点でカードを持っていた生徒（あとでカードを付け替えても、記録は当時の生徒のまま）
            $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
            // 端末が送る冪等キー（同じタッチの再送で行を増やさない）。管理者の「入校証の照合・登録」のタッチは null
            //（null どうしは一意制約に引っかからない）
            $table->uuid('request_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent(); // タッチした時刻
            $table->index(['student_id', 'created_at']);  // 「この生徒がいつタッチしたか」を探しやすくする
            $table->index('created_at'); // 保持期間を過ぎた行を消すときに使う
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_reads');
    }
};