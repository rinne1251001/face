<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 授業と時間割は「一緒に作って一緒に消す」関係なので、1ファイルにまとめている
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            // どの年度の授業か（授業がある年度は削除できない）
            $table->foreignId('academic_year_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->unsignedTinyInteger('grade');   // 学年
            // 「教室と担当教師」を、選んだクラスごとに決めるか（授業の画面の「クラスごとの時間割にする」）
            //   false … クラスを選んでいても、クラスを分けずに、教室ごとに決める（クラスが混ざった授業）
            $table->boolean('rooms_by_class')->default(true);
            $table->date('start_date')->nullable(); // 年度更新でコピーした直後は空。あとで登録する
            $table->date('end_date')->nullable();
            $table->timestamps();
        });

        // 毎週の時間割（曜日と時限）と、その時間割を使う期間（App\Actions\Subjects\ChangeTimetable）
        //   starts_on … この時間割を使い始める日。1970-01-01 は「年度の最初から」
        //   ends_on   … この時間割を使う最後の日。9999-12-31 は「終わりを決めていない（いまの時間割）」
        //   年度の途中で曜日・時限を変えるときは、行を消さずに ends_on を入れて、新しい行を作る
        //   （過去の日の授業・出席率・登校時間を、その日の時間割で判定するため。期間の書き方は student_subject と同じ）
        Schema::create('subject_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->unsignedTinyInteger('period_start');
            $table->unsignedTinyInteger('period_end');
            $table->date('starts_on')->default('1970-01-01');
            $table->date('ends_on')->default('9999-12-31');
            $table->timestamps();

            // いまの時間割（ends_on が 9999-12-31）に、同じ授業の同じ曜日は1つだけ。曜日での絞り込みにもこの索引が使われる
            $table->unique(['subject_id', 'day_of_week', 'ends_on']);
            // ※ index(['day_of_week', 'period_start']) はどこからも使われていないので削除した
        });

        // その曜日の授業の「教室と担当教師」（1つの曜日に何行でも持てる）
        //   クラスを選んだ授業（rooms_by_class が true）… クラスごとに1行（school_class_id あり）
        //   クラスを選ばない授業・クラスが混ざった授業・「＋追加」した欄 … 教室ごとに1行（school_class_id は空）
        Schema::create('subject_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_schedule_id')->constrained()->cascadeOnDelete();
            // クラスを削除したら、そのクラスの行も消す
            $table->foreignId('school_class_id')->nullable()->constrained()->cascadeOnDelete();
            // 教室・教師は決まっていなくてもよい。削除したら「未設定」に戻す
            $table->foreignId('classroom_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // 作った順の逆（子 → 親）に消す
        Schema::dropIfExists('subject_schedule_rooms');
        Schema::dropIfExists('subject_schedules');
        Schema::dropIfExists('subjects');
    }
};
