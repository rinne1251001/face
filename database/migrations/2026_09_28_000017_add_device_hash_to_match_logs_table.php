<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 出席URLで照合した端末の目印（RemoteCheckinRequest::clientInfo()）
        //   ブラウザが localStorage に持つ乱数（端末ID）を、出席URLごとに HMAC にしたもの（端末ID そのものは残さない）
        //   出席URLごとに値が変わるので、ほかの授業の記録と突き合わせて、生徒の端末を追いかけることはできない
        //   同じ出席URLで、同じ端末からほかの生徒も記録したら、どちらの出席にも「要確認」を付ける（RemoteCheckinController）
        //   IP アドレス・ブラウザと同じく、照合ログといっしょに retention.match_logs_days 日たったら消える
        Schema::table('match_logs', function (Blueprint $table): void {
            $table->char('device_hash', 64)->nullable()->after('user_agent');
        });
    }

    public function down(): void
    {
        Schema::table('match_logs', function (Blueprint $table): void {
            $table->dropColumn('device_hash');
        });
    }
};
