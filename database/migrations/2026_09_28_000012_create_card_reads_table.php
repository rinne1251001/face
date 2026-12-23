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
            // どのカードか（タッチの記録があるカードは削除できない。使わないカードは is_active を false にする）
            $table->foreignId('student_card_id')->constrained()->restrictOnDelete();
            // タッチした時点でカードを持っていた生徒（あとでカードを付け替えても、記録は当時の生徒のまま。タッチの記録がある生徒は削除できない）
            $table->foreignId('student_id')->nullable()->constrained()->restrictOnDelete();
            // どの端末でタッチしたか（監査のため。記録があるカメラ・先生は削除できない）
            //   camera_id              … 教室のカメラでタッチした（先生の受付の画面・管理者のタッチなら null）
            //   recorded_by_teacher_id … 先生の受付の画面でタッチした（カメラ・管理者のタッチなら null）
            //   管理者の「入校証の照合・登録」のタッチは、どちらも null
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->restrictOnDelete();
            $table->foreignId('recorded_by_teacher_id')->nullable()->constrained('teachers')->restrictOnDelete();
            // 端末が送る冪等キー（同じタッチの再送で行を増やさない）。管理者の「入校証の照合・登録」のタッチは null
            // （null どうしは一意制約に引っかからない）
            $table->uuid('request_id')->nullable()->unique();
            // 入校証のみの受付でのタッチか（このタッチで出席を記録する）。入校証＋顔認証・管理者のタッチは false
            //   同じ request_id の送り直しは、あとから受付の方法が変わっていても、最初のタッチと同じ方法で扱う（Camera\MatchController::card()）
            $table->boolean('card_only')->default(false);
            // かざした時刻（あとから届いたタッチでも、実際に起きた時刻がわかるように）
            //   captured_at … 判定に使った時刻（App\Services\Checkin\OccurredAt の at。出席の記録の checked_at と同じ）
            //   time_source … captured_at が、どの時刻か（server / client / client_delayed。出席の記録の time_source と同じ）
            //   管理者の「入校証の照合・登録」のタッチは、どちらも null
            $table->timestamp('captured_at', 3)->nullable();
            $table->string('time_source', 20)->nullable();
            $table->timestamp('created_at')->useCurrent(); // サーバーに届いた時刻
            $table->index(['student_id', 'created_at']);  // 「この生徒がいつタッチしたか」を探しやすくする
            $table->index('created_at'); // 保持期間を過ぎた行を消すときに使う
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_reads');
    }
};
