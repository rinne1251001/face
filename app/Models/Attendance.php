<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 出席記録（1人の生徒 × 1つの授業 × 1日 × 1時限 で1件）
class Attendance extends Model
{
    // 出席の状態（DBに入る値 => 画面に出す名前）
    public const STATUSES = [
        'present' => '出席',
        'late' => '遅刻',
        'excused' => '公欠',
        'absent' => '欠席',
    ];

    // 記録の方法
    public const METHODS = [
        'face' => '顔認証',
        'card_face' => '入校証＋顔認証',
        'card' => '入校証のみ', // 顔認証をしていない（他人の入校証でも記録できてしまうので、ほかと区別しておく）
        'manual' => '手動',
    ];

    // date は 'Y-m-d' の文字列のまま扱う（DB の date 型と比べやすくするため、日付型への変換はしない）
    protected $fillable = ['student_id', 'subject_id', 'date', 'period', 'status', 'method', 'match_log_id', 'teacher_id'];

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    // 手動で登録した教師（顔認証・入校証のときは null）
    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    // 顔認証で記録したときの照合ログ（手動・入校証のみで登録したときは null）
    /** @return BelongsTo<MatchLog, $this> */
    public function matchLog(): BelongsTo
    {
        return $this->belongsTo(MatchLog::class);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function methodLabel(): string
    {
        return self::METHODS[$this->method] ?? $this->method;
    }
}