<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 生徒（年度が変わっても同じ行を使い続ける。学科・学年・クラス・出席番号は enrollments に持たせる）
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('furigana', 300);
            $table->string('student_number', 20)->unique();     // 学籍番号
            $table->boolean('is_active')->default(true); // false なら照合対象外
            // 照合の対象から外した日時（卒業・退学・停止。対象のあいだは null）
            // 顔写真と特徴量の保持期間を数える起点にする（FaceSample::prunable()。Student::booted() が自動で入れる）
            $table->timestamp('deactivated_at')->nullable();
            // 照合の対象から外す日（この日の 0 時から対象外。決まっていなければ null）
            // 年度が終わる前に年度更新をしたときの、卒業・退学する生徒（年度の最終日の次の日。App\Actions\Roster\DeactivateStudents）
            $table->date('deactivates_on')->nullable();
            $table->timestamps();

            // 保持期限を過ぎた顔写真を探すときに使う（FaceSample::prunable()）
            $table->index(['is_active', 'deactivated_at']);
        });

        // 在籍（1人の生徒 × 1つの年度 で1件。その年度の学科・学年・クラス・出席番号）
        // クラスと出席番号は、決まるまで空（null）のままにしておける
        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            // 在籍がある年度は削除できない
            $table->foreignId('academic_year_id')->constrained()->restrictOnDelete();
            // その年度の学科（必須）。転科した生徒は、年度によって学科が違う。在籍がある学科は削除できない
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('grade'); // その年度の学年
            // クラス（未定なら null。クラスを削除したら「未定」に戻す）
            $table->foreignId('school_class_id')->nullable()->constrained()->nullOnDelete();
            $table->string('attend_number', 20)->nullable(); // 出席番号（未定なら null）
            // 年度末の結果：promoted / repeated / graduated / withdrawn（年度更新をするまでは null）
            $table->string('result', 10)->nullable();
            $table->timestamps();

            // 1人の生徒は、1つの年度に1回だけ在籍する
            $table->unique(['student_id', 'academic_year_id']);
            // 同じクラスの中で出席番号は重複しない（null どうしは重複とみなされないので、未定の生徒は何人いてもよい）
            $table->unique(['school_class_id', 'attend_number']);
            // 「この年度の◯年生」を探すときに使う
            $table->index(['academic_year_id', 'grade']);
        });

        // 前にいたクラス（年度の途中でクラスを替えた生徒だけ。いまのクラスは enrollments にある）
        //   過去の日の出欠を、その日のクラスで判定するため（App\Services\PastClass。変えるのは App\Actions\Roster\ChangeClass）
        Schema::create('past_classes', function (Blueprint $table) {
            $table->foreignId('enrollment_id')->constrained()->cascadeOnDelete();
            // 前にいた生徒がいるクラスは削除できない（いつ、どのクラスにいたかが、わからなくなるため）
            $table->foreignId('school_class_id')->constrained()->restrictOnDelete();
            $table->string('attend_number', 20)->nullable(); // そのときの出席番号（担任のクラスの表の並び順）
            $table->date('starts_on'); // このクラスの初日（年度の最初からなら 1970-01-01。TakingPeriod::FROM_START）
            $table->date('ends_on');   // このクラスの最後の日
            $table->primary(['enrollment_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('past_classes');
        Schema::dropIfExists('enrollments');
        Schema::dropIfExists('students');
    }
};
