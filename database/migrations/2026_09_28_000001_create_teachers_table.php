<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teachers', function (Blueprint $table) {
            $table->id();
            $table->string('login_id', 50)->unique();
            $table->string('password');
            $table->string('name', 100);
            $table->boolean('can_login')->default(true); // false ならログインできない（退職した教師など。記録は残す）
            // ログインできなくなる日（この日の 0 時から。決まっていなければ null）
            // 年度が終わる前に年度更新をしたときの、続けない教師（年度の最終日の次の日。App\Actions\Roster\EndTeacherLogins）
            $table->date('login_ends_on')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teachers');
    }
};
