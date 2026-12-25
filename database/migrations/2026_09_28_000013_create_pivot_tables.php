<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 教師が受け持つクラス（0個以上）
        Schema::create('school_class_teacher', function (Blueprint $table) {
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->primary(['school_class_id', 'teacher_id']);
        });

        // 生徒が受講する授業（1つ以上）と、受講の期間（App\Services\TakingPeriod）
        //   starts_on … 受講を始める日（この日から受ける）。1970-01-01 は「年度の最初から」
        //   ends_on   … 受講の最後の日（この日まで受ける）。9999-12-31 は「終わりを決めていない（いまも受けている）」
        //   受講をやめるときは、行を消さずに ends_on を入れる（やめるまでの出欠を、表にも集計にも残すため）
        //   null にしないで日付を入れておくのは、「いまも受けている行は、1人・1授業に1行まで」を主キーで守るため
        //   （null どうしは一意制約に引っかからない）。やめたあとで、また受け始めたら、2行になる
        Schema::create('student_subject', function (Blueprint $table) {
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->date('starts_on')->default('1970-01-01');
            $table->date('ends_on')->default('9999-12-31');
            $table->primary(['student_id', 'subject_id', 'ends_on']);
            $table->index(['subject_id', 'ends_on']); // その授業の、その日の受講生を探す（受付・出席一覧）
        });

        // 受講生ごとの教室（授業の画面の「生徒入力」で、曜日ごとに選ぶ。その曜日の「教室と担当教師」の行の教室から選ぶ）
        //   選んでいない生徒・曜日は行がない（クラスの行の教室など、いままでどおりの決め方）
        //   曜日の時間割（subject_schedules）は、年度の途中で変えると別の行になるので、時間割ではなく「授業・曜日」で持つ
        //   授業・生徒・教室を消すと、この行も一緒に消える（生徒は「指定なし」に戻る）
        Schema::create('subject_student_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week'); // 1 = 月 … 7 = 日（Subject::DAYS）
            $table->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $table->unique(['subject_id', 'student_id', 'day_of_week']);
        });

        // 授業を受けるクラス（0個以上）
        // 授業の画面でクラスを選ぶと、そのクラスの生徒が上の student_subject にも入る
        Schema::create('school_class_subject', function (Blueprint $table) {
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->primary(['school_class_id', 'subject_id']);
        });

        // 教師が担当する授業（1つ以上）
        Schema::create('subject_teacher', function (Blueprint $table) {
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->primary(['subject_id', 'teacher_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subject_teacher');
        Schema::dropIfExists('school_class_subject');
        Schema::dropIfExists('subject_student_rooms');
        Schema::dropIfExists('student_subject');
        Schema::dropIfExists('school_class_teacher');
    }
};
