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
        // 日付ごとの例外（祝日は自動なので、ここには学校独自の休みと振替だけを入れる）
        //   timetable_date が null … その日は授業なし（休校・学校行事など）
        //   timetable_date が日付 … その日は「その日付の時間割」で授業
        //     例：11/7（土）に、11/3（火・祝日）の授業をする → date = 11/7、timetable_date = 11/3
        //     曜日だけでなく「どの週の」まで決まるので、授業の期間（前期・後期など）もその日付で判定される
        //     祝日に授業をする日は、timetable_date に同じ日付を入れる
        Schema::create('calendar_days', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->date('timetable_date')->nullable();
            $table->string('note', 100)->nullable(); // 画面に出すメモ（例：文化祭、11/3の振替）
            $table->timestamps();
        });

        // 変則授業（年に数回だけなど、曜日が決まっていない授業。日付と時限を1回ずつ登録する）
        Schema::create('special_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedTinyInteger('period_start');
            $table->unsignedTinyInteger('period_end');
            $table->string('note', 100)->nullable();
            $table->timestamps();
            $table->unique(['subject_id', 'date']); // 同じ授業は1日に1回まで（毎週の時間割と同じ考え方）
            $table->index('date');
        });

        // クラスごとの授業変更
        Schema::create('class_lesson_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('group_id');            // 一緒に登録した変更のまとまり（取り消しもまとめて行う）
            $table->string('type', 10);          // change / cancel / move / swap / add
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedTinyInteger('period_start');
            $table->unsignedTinyInteger('period_end');
            $table->foreignId('from_subject_id')->nullable()->constrained('subjects')->cascadeOnDelete();
            $table->foreignId('to_subject_id')->nullable()->constrained('subjects')->cascadeOnDelete();
            $table->string('note', 100)->nullable();
            $table->timestamps();
            $table->index(['date', 'school_class_id']);
            $table->index('group_id');
        });

        // 時間割の版（1行だけ）。授業・休校や振替・変則授業・授業変更を保存するたびに +1 する（App\Services\TimetableVersion）
        // 教室ごとの「その日の授業」のキャッシュのキーに入れて、時間割が変わったら作り直させる
        Schema::create('timetable_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('version');
        });
        DB::table('timetable_state')->insert(['id' => 1, 'version' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('timetable_state');
        Schema::dropIfExists('class_lesson_changes');
        Schema::dropIfExists('special_classes');
        Schema::dropIfExists('calendar_days');
    }
};
