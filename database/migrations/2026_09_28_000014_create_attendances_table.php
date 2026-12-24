<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendances', function (Blueprint $table): void {
            $table->id();
            // 出席記録がある生徒・授業は削除させない（記録は監査のために残す。生徒は「照合の対象にする」を外して止める）
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->unsignedTinyInteger('period');
            // 打刻が起きた時刻（出席・遅刻の判定に使った時刻）。created_at はサーバーに届いた時刻として残る
            // 手動で登録した出欠は null
            $table->timestamp('checked_at')->nullable();
            // 判定に使った時刻の根拠（App\Services\Checkin\OccurredAt。手動で登録した出欠は null / false）
            //   time_source        … どの時刻で判定したか（server / client / client_delayed）
            //   client_captured_at … 端末が送ってきた時刻そのもの（使わなかったときも残す。送られてこなければ null）
            //   needs_review       … 先生の確認が必要か（回線が切れていて、あとから届いた打刻）
            $table->string('time_source', 20)->nullable();
            $table->timestamp('client_captured_at', 3)->nullable();
            //   conflict_at        … この記録と食い違う打刻が、あとから届いた：その打刻の、かざした・写した時刻（RecordAttendance::flagConflict()）
            $table->timestamp('conflict_at', 3)->nullable();
            $table->boolean('needs_review')->default(false);
            $table->string('status', 20)->default('present');
            $table->string('method', 20);
            $table->foreignId('match_log_id')->nullable()->constrained()->nullOnDelete();
            // 端末が送る冪等キー（同じ受付の再送を見分ける）。1回の受付で複数の授業を記録することがあるので一意にはしない
            $table->uuid('request_id')->nullable();
            $table->foreignId('teacher_id')->nullable()->constrained()->restrictOnDelete(); // 手動で登録・変更した先生
            // どの端末で記録したか（監査のため。入校証のみの受付には照合ログがないので、ここに残す）
            //   camera_id              … 教室のカメラで記録した（先生の端末・手動の記録なら null）
            //   recorded_by_teacher_id … 先生の受付の画面で記録した（カメラ・手動の記録なら null）
            //   記録があるカメラ・先生は削除できない（だれが・どこで記録したかが、わからなくなるため）
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->restrictOnDelete();
            $table->foreignId('recorded_by_teacher_id')->nullable()->constrained('teachers')->restrictOnDelete();
            $table->timestamps();

            // 二重登録の防止（クラス別の一覧のように「生徒」から探すときもこれが使われる）
            $table->unique(['student_id', 'subject_id', 'date', 'period']);
            // 出席受付・出席一覧・人数の集計は「授業・日付・時限」で探すので、その順の索引を付ける
            $table->index(['subject_id', 'date', 'period']);
            // 「確認が必要な打刻」を授業・日付ごとに探す
            $table->index(['needs_review', 'subject_id', 'date'], 'attendances_needs_review_index');
            // 受付（request_id）で記録した出席を探す（照合ログの画面で、入校証のタッチと、そのタッチで記録した出席を結びつける）
            $table->index('request_id');
        });

        // 出欠の手動変更の記録（だれが・いつ・何から何に変えたか）
        // 生徒・授業を削除しても記録を残すため、student_id と subject_id には外部キーを張らない
        Schema::create('attendance_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('subject_id');
            $table->date('date');
            $table->unsignedTinyInteger('period');
            // change … 出欠を変えた（ApplyManualChanges）／ review … 遅れて届いた打刻を確認済みにした（状態は変えていない。ConfirmReviews）
            // conflict … 記録済みの出欠と食い違う打刻が、遅れて届いた（状態は変えていない。RecordAttendance）
            $table->string('action', 20)->default('change');
            $table->string('before_status', 20)->nullable(); // null = 変更前は記録がなかった
            $table->string('after_status', 20)->nullable();  // null = 未記録に戻した（記録を消した）
            $table->string('before_method', 20)->nullable(); // 変更前の記録の方法（顔認証だったものを手動で変えた、などがわかる）
            // 変えた記録を作った受付の request_id（顔認証・入校証の記録だけ）。その受付の送り直しは記録し直さない（RecordAttendance）
            $table->uuid('request_id')->nullable();
            $table->foreignId('teacher_id')->nullable()->constrained()->restrictOnDelete(); // 変えた先生（変更の記録がある先生は削除できない）
            $table->timestamp('created_at')->useCurrent();

            // 「この授業・この日・この時限」の変更履歴と、「この生徒」の変更履歴を探す
            $table->index(['subject_id', 'date', 'period']);
            $table->index(['student_id', 'created_at']);
            $table->index('request_id'); // 送り直しが届いたときに、先生が変えた受付かを調べる（RecordAttendance）
        });

        // 終わった月の、授業ごとの出欠の集計（App\Services\AttendanceMonthStats。分析の画面を開くたびに、年度の初めから数え直さないため）
        //   数え直せる値なので、消えても困らない（次に分析の画面を開いたときに、作り直される）
        //   revision       … その月の出欠を変えるたびに +1 する（ApplyManualChanges）
        //   built_revision … 集計したときの revision（違っていれば、集計したあとで出欠が変わったので使わない。null はまだ集計していない）
        //   signature      … 集計したときの、受講生・クラス・休学・時間割の印（違っていれば使わない）
        //   lessons        … 出欠を取ったコマの数
        //   payload        … 1人 × 曜日 × 時限ごとの、状態ごとのコマ数（JSON）
        Schema::create('attendance_month_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7); // 例：2026-10
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedInteger('built_revision')->nullable();
            $table->char('signature', 64)->nullable();
            $table->unsignedInteger('lessons')->default(0);
            $table->mediumText('payload')->nullable();
            $table->unique(['subject_id', 'month']);
        });

        // 終わった年度の、生徒ごとの月別の出席率・公欠率・遅刻率・欠席率（年度・学年ごとに1行。App\Services\PastYearTrends）
        //   生徒の分析の「推移が似ている卒業生・退学生」で使う。夜のうちに数えておき、画面は読むだけにする
        //   source  … 数えたときの、もとの状態の印（変わっていたら、次の夜に数え直す）
        //   payload … 生徒ID => 線 => 割合（年度の月の順）の JSON
        Schema::create('past_year_trends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('academic_year_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('grade');
            $table->string('source', 100);
            $table->mediumText('payload');
            $table->timestamp('built_at');
            $table->unique(['academic_year_id', 'grade']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('past_year_trends');
        Schema::dropIfExists('attendance_month_stats');
        Schema::dropIfExists('attendance_changes');
        Schema::dropIfExists('attendances');
    }
};
