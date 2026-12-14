<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('image_path')->nullable();   // storage/app/private からの相対パス
            $table->text('embedding');                  // 正規化済みの特徴量（float32 を暗号化した文字列。App\Casts\EncryptedVector）
            $table->unsignedSmallInteger('dimension');
            $table->string('model_version', 50);
            $table->timestamps();
            $table->index(['model_version', 'student_id']);
        });

        // 照合用の索引の版（1行だけ）。顔写真の追加・削除や、生徒の有効/停止を変えるたびに、
        // 同じトランザクションで +1 する。キャッシュのキーにこの版を入れるので、どのサーバーでも古い索引は使われない
        Schema::create('face_index_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('version');
        });
        DB::table('face_index_state')->insert(['id' => 1, 'version' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('face_index_state');
        Schema::dropIfExists('face_samples');
    }
};