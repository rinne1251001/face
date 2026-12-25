<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\MillisecondDateTime;
use App\Enums\AttendanceMethod;
use App\Enums\AttendanceStatus;
use App\Enums\TimeSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 出席記録（1人の生徒 × 1つの授業 × 1日 × 1時限 で1件。DB の一意制約で二重登録を防ぐ）
 *
 * @property int $id
 * @property int $student_id
 * @property int $subject_id
 * @property string $date 'Y-m-d' の文字列のまま扱う（DB の date 型と比べやすいため）
 * @property int $period
 * @property AttendanceStatus $status
 * @property AttendanceMethod $method
 * @property int|null $match_log_id
 * @property int|null $teacher_id
 * @property CarbonImmutable|null $checked_at 打刻が起きた時刻（判定に使った時刻。手動の記録は null）
 * @property TimeSource|null $time_source 判定にどの時刻を使ったか（手動の記録は null）
 * @property CarbonImmutable|null $client_captured_at 端末が送ってきた時刻そのもの（使わなかったときも残す）
 * @property CarbonImmutable|null $conflict_at この記録と食い違う打刻が、あとから届いた：その打刻の、かざした・写した時刻（RecordAttendance::flagConflict()。先生が確認済みにする・付け直すと null に戻る）
 * @property bool $needs_review 先生の確認が必要か（回線が切れていて、あとから届いた打刻・食い違う打刻が届いた・出席URLで同じ端末から何人も記録した など。reviewNote()）
 * @property string|null $request_id 端末が送る冪等キー（同じ受付の再送を見分ける）
 * @property int|null $camera_id 教室のカメラで記録した（先生の受付の画面・手動の記録なら null）
 * @property int|null $recorded_by_teacher_id 先生の受付の画面で記録した（カメラ・手動の記録なら null。手動の記録の先生は teacher_id）
 * @property int|null $remote_link_id 出席URLで記録した（どの出席URLか。カメラ・先生の受付・手動の記録なら null）
 */
class Attendance extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'student_id',
        'subject_id',
        'date',
        'period',
        'status',
        'method',
        'match_log_id',
        'teacher_id',
        'checked_at',
        'time_source',
        'client_captured_at',
        'conflict_at',
        'needs_review',
        'request_id',
        'camera_id',
        'recorded_by_teacher_id',
        'remote_link_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => AttendanceStatus::class,
            'method' => AttendanceMethod::class,
            'period' => 'integer',
            'checked_at' => 'immutable_datetime',
            'time_source' => TimeSource::class,
            'client_captured_at' => MillisecondDateTime::class, // ミリ秒まで残す
            'conflict_at' => MillisecondDateTime::class,
            'needs_review' => 'boolean',
            'remote_link_id' => 'integer',
        ];
    }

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

    // 手動で登録・変更した教師（顔認証・入校証の記録は null）
    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    // 記録した教室のカメラ（先生の受付の画面・手動の記録は null）
    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    // 受付の画面で記録した先生（カメラ・手動の記録は null。手動で登録・変更した先生は teacher()）
    /** @return BelongsTo<Teacher, $this> */
    public function recordedByTeacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'recorded_by_teacher_id');
    }

    // 記録した出席URL（カメラ・先生の受付の画面・手動の記録は null）
    /** @return BelongsTo<RemoteLink, $this> */
    public function remoteLink(): BelongsTo
    {
        return $this->belongsTo(RemoteLink::class);
    }

    // 顔認証の照合ログ（手動・入校証のみの記録は null）
    /** @return BelongsTo<MatchLog, $this> */
    public function matchLog(): BelongsTo
    {
        return $this->belongsTo(MatchLog::class);
    }

    // 「要確認」の理由（出席一覧・担任の表の「要確認」の印に、マウスを乗せると出る文）
    //   食い違う打刻が、あとから届いた（conflict_at がある。RecordAttendance::flagConflict()。どんな打刻かは attendance_changes の conflict）
    //   出席URLの記録 … 同じ端末から、ほかの生徒の出席も記録された（RemoteCheckinController::flagSharedDevice()）か、
    //                   同じ接続元からキーワードの間違いが続いている間に、はじめてのブラウザで記録した（WrongKeywords）
    //   それ以外      … 回線が切れていて、あとから届いた打刻（端末の時刻で判定した境目の打刻も含む。OccurredAt::needsReviewFor()）
    public function reviewNote(): string
    {
        if ($this->conflict_at !== null) {
            $punched = $this->conflict_at->format('H:i:s');

            return $this->method === AttendanceMethod::Manual
                ? "手動で付けた出欠と食い違う打刻が、あとから届きました（かざした・写した時刻 {$punched}）。出欠が合っているか確かめてください。"
                : "この記録（{$this->checked_at?->format('H:i:s')}）より先の打刻が、あとから届きました（かざした・写した時刻 {$punched}）。出欠が合っているか確かめてください。";
        }
        if ($this->method === AttendanceMethod::Url) {
            return '出席URLで、同じ端末からほかの生徒の出席も記録されたか、同じ回線からキーワードの間違いが続いている間に記録されました。本人が記録したか確かめてください。';
        }

        // かざした・写した時刻は、判定に使った時刻（端末の時計がずれていたときは、直したあとの時刻。CheckinTime::resolve()）
        $captured = ($this->checked_at ?? $this->client_captured_at)?->format('H:i:s') ?? '不明';
        $received = $this->created_at?->format('H:i:s') ?? '不明';

        return "回線が切れていて、あとから届いた打刻です（かざした・写した時刻 {$captured} ／ 届いた時刻 {$received}）。出欠が合っているか確かめてください。";
    }

    public function statusLabel(): string
    {
        return $this->status->label();
    }

    public function methodLabel(): string
    {
        return $this->method->label();
    }
}
