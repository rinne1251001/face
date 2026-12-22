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

        // 生徒が受講する授業（1つ以上）
        Schema::create('student_subject', function (Blueprint $table) {
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->primary(['student_id', 'subject_id']);
        });

        // 受講生ごとの教室（授業の画面の「生徒入力」で、曜日ごとに選ぶ。その曜日の「教室と担当教師」の行の教室から選ぶ）
        //   選んでいない生徒・曜日は行がない（クラスの行の教室など、いままでどおりの決め方）
        //   曜日の時間割（subject_schedules）は保存のたびに作り直すので、時間割ではなく「授業・曜日」で持つ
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
