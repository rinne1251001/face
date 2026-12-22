<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 入校証（FeliCa）。生徒が決まる前のカードも保存できるように student_id は null 可
        Schema::create('student_cards', function (Blueprint $table) {
            $table->id();
            // 生徒を削除したら、カードは消さずに「誰のものでもない」状態に戻す
            $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
            // IDm（16桁の16進数）は、平文では置かない（App\Models\StudentCard。使う側は $card->idm で読み書きする）
            //   データベースの中身だけが漏れたときに、カードを複製されないようにするため
            //   idm_hash      … 検索用の HMAC-SHA256。同じカードは1枚だけ（一意）
            //   idm_encrypted … 画面に出すときに戻す、暗号化した値
            //   鍵は FACE_DATA_KEY（空なら APP_KEY。App\Services\Face\FaceDataEncrypter）。鍵をなくすと IDm は戻せない
            $table->char('idm_hash', 64)->unique();
            $table->text('idm_encrypted');
            $table->boolean('is_active')->default(true); // 紛失したら false
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_cards');
    }
};
