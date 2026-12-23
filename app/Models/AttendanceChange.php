<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 出欠の手動変更の記録（だれが・いつ・何から何に変えたか）。書き換え・削除はしない
//   action … change（出欠を変えた。ApplyManualChanges）／ review（遅れて届いた打刻を確認済みにした。状態は変えていない。ConfirmReviews）
//            conflict（記録済みの出欠と食い違う打刻が、遅れて届いた。出欠は変えていない。RecordAttendance）
//              手動の出欠と、かざした打刻 ／ あとでかざした打刻の記録と、先にかざした打刻（before_method でわかる）
//              before_status はいまの記録、after_status は届いた打刻で判定した出欠、request_id はその打刻の受付
//   before_status / after_status … 出席の状態の値（present など）。null は「記録なし」
//   request_id … 変えた記録を作った受付の request_id（顔認証・入校証の記録だけ）。
//                この受付の送り直しが届いても、記録し直さない（RecordAttendance）
//   student_id / subject_id には外部キーを張っていない（生徒・授業を消しても記録を残すため）
class AttendanceChange extends Model
{
    public const ACTION_CHANGE = 'change';

    public const ACTION_REVIEW = 'review';

    public const ACTION_CONFLICT = 'conflict';

    // この表には created_at だけがある（updated_at を書き込もうとしないようにする）
    public const UPDATED_AT = null;

    protected $fillable = [
        'student_id',
        'subject_id',
        'date',
        'period',
        'action',
        'before_status',
        'after_status',
        'before_method',
        'request_id',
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

    // 変更した教師（変更の記録がある教師は削除できない）
    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }
}
