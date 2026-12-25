<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 教室に置きっぱなしにするカメラ（パソコン）
        // 教室を選んでパスワードを入れるとログインでき、ログインしたまま顔の照合に使う
        Schema::create('cameras', function (Blueprint $table) {
            $table->id();
            // どの教室のカメラか（1つの教室に1台。教室を削除したらカメラも削除）
            $table->foreignId('classroom_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('login_id', 50)->unique();
            $table->string('password');  // ハッシュ化して保存する（モデルの casts で自動）
            $table->boolean('can_login')->default(true); // false ならログインできない（記録は残す）
            // 受付の状態（セッションには入れない。セッションはリクエストの最後にまるごと書き戻されるので、
            // 同時に動いていたリクエストが古い状態で上書きしてしまう）
            //   変えるときは UPDATE で、その列だけを書き換える（App\Models\Camera::updateCheckinState()）
            //   checkin_mode … 受付の方法（App\Enums\CheckinMode の値：card_face／face／card）
            //   paused_at    … 一時停止した日時（受付中なら null）
            $table->string('checkin_mode', 20)->default('card_face');
            $table->timestamp('paused_at')->nullable();
            // 教室のパソコンが動いているか（画面を開いている間、1分ごとに授業の一覧を聞きに来るので、そのときに書く。App\Models\Camera::markSeen()）
            //   last_seen_at  … 最後に通信した日時（まだ一度もなければ null）
            //   pending_count … そのときに、端末にたまっていた未送信の受付の件数（わからなければ null）
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedSmallInteger('pending_count')->nullable();
            $table->rememberToken();     // 「ログインしたままにする」ために使う
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cameras');
    }
};
