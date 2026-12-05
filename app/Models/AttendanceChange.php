<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 出欠の手動変更の記録（だれが・いつ・何から何に変えたか）。ApplyManualChanges が作る（書き換え・削除はしない）
//   before_status / after_status … 出席の状態の値（present など）。null は「記録なし」
//   student_id / subject_id には外部キーを張っていない（生徒・授業を消しても記録を残すため）
class AttendanceChange extends Model
{
    // この表には created_at だけがある（updated_at を書き込もうとしないようにする）
    public const UPDATED_AT = null;

    protected $fillable = [
        'student_id',
        'subject_id',
        'date',
        'period',
        'before_status',
        'after_status',
        'before_method',
        'teacher_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'period' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    // 変更した教師（教師を削除したときは null）
    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }
}