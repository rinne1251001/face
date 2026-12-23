<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ReadsClock;
use App\Observers\FaceIndexObserver;
use App\Observers\RosterObserver;
use App\Services\TakingPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[ObservedBy([FaceIndexObserver::class, RosterObserver::class])]
class Student extends Model
{
    use ReadsClock; // clockNow()（照合の対象から外した日時。保持期間の判定 FaceSample::prunable() と同じ時計）

    // 学籍番号の長さの上限（students.student_number の長さ。入力のチェックで使う）
    public const NUMBER_MAX = 20;

    // deactivated_at・deactivates_on は入れない（is_active を変えたときに booted() が自動で変える。画面からは受け取らない）
    protected $fillable = ['name', 'furigana', 'student_number', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'deactivated_at' => 'immutable_datetime', 'deactivates_on' => 'immutable_date'];
    }

    // 照合の対象から外した日時（deactivated_at）を記録する。対象に戻したら空にする
    //   顔写真と特徴量は、この日時から config/school.php の retention.face_samples_days_after_leave 日たつと消える（FaceSample::prunable()）
    //   決めておいた「外す日」（deactivates_on）は、管理者が手で外した・戻したときに取り消す（手で変えた内容を、あとから自動で変えないように）
    //   query()->update() で is_active を変えるときは、ここを通らないので、どちらも一緒に入れる（DeactivateStudents）
    protected static function booted(): void
    {
        static::saving(static function (Student $student): void {
            if ($student->isDirty('is_active')) {
                $student->deactivated_at = $student->is_active ? null : self::clockNow();
                $student->deactivates_on = null;
            }
        });
    }

    // いつまで照合の対象か（年度が終わる前に年度更新をした、卒業・退学する生徒。年度の最終日。決まっていない・もう外れているなら null）
    public function activeUntil(): ?CarbonImmutable
    {
        return $this->is_active ? $this->deactivates_on?->subDay() : null;
    }

    // 受講する授業（1つ以上。いまも受けている授業。受講をやめた授業は入らない。受講の期間は TakingPeriod）
    //   足す・外すのは App\Actions\Roster\ChangeTaking（attach()・detach()・sync() は使わない）
    /** @return BelongsToMany<Subject, $this> */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class)->wherePivot('ends_on', TakingPeriod::NO_END);
    }

    // 受けたことがある授業（受講をやめた授業も。やめてまた始めた授業は2回出る）
    //   ある日に受けていた授業だけにするときは TakingPeriod::whereTaking() を付ける
    /** @return BelongsToMany<Subject, $this> */
    public function takenSubjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class)->withPivot('starts_on', 'ends_on');
    }

    /** @return HasMany<FaceSample, $this> */
    public function faceSamples(): HasMany
    {
        return $this->hasMany(FaceSample::class);
    }

    /** @return HasMany<Attendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    // この生徒の名前が残っている記録があるか（あれば削除しない。だれのタッチ・照合だったかが、わからなくなるため）
    //   出席の記録・出欠の変更の記録・入校証のタッチ・照合ログ（いちばん近かった生徒。2番目に近かっただけなら、記録とはみなさない）
    //   タッチの記録と照合ログは、保持期間を過ぎると消える（config/school.php の retention）
    //   データベースでも、外部キーを restrictOnDelete にしてあるので、画面を通らない削除も断られる（出欠の変更の記録には、外部キーがない）
    public function hasRecords(): bool
    {
        return $this->attendances()->exists()
            || AttendanceChange::query()->where('student_id', $this->id)->exists()
            || $this->cardReads()->exists()
            || MatchLog::query()->where('student_id', $this->id)->exists();
    }

    // 入校証（紛失したものも含む）
    /** @return HasMany<StudentCard, $this> */
    public function cards(): HasMany
    {
        return $this->hasMany(StudentCard::class);
    }

    // 入校証をタッチした記録
    /** @return HasMany<CardRead, $this> */
    public function cardReads(): HasMany
    {
        return $this->hasMany(CardRead::class);
    }

    // 年度の途中の休学・退学（並べるときは、読み込むときに start_date の順にする）
    /** @return HasMany<StudentLeave, $this> */
    public function leaves(): HasMany
    {
        return $this->hasMany(StudentLeave::class);
    }

    // その年度に在籍している生徒だけに絞る（使い方：$subject->students()->enrolledIn($subject->academic_year_id)）
    //   授業の受講生として扱う（受付・出席一覧・人数・分析に出す）のは、授業の年度に在籍している生徒だけ（LessonRoster と同じ）
    /** @param  Builder<Student>  $query */
    public function scopeEnrolledIn(Builder $query, int $academicYearId): void
    {
        $query->whereHas('enrollments', fn (Builder $enrollment) => $enrollment->where('academic_year_id', $academicYearId));
    }

    // その日に、休学中でも退学済みでもない生徒だけに絞る（使い方：$subject->students()->attendingOn($date)）
    /** @param  Builder<Student>  $query */
    public function scopeAttendingOn(Builder $query, CarbonInterface $date): void
    {
        $query->whereDoesntHave('leaves', fn (Builder $leave) => $leave->covering($date));
    }

    // 在籍（年度ごとに1件。過去の年度の分も残る）
    /** @return HasMany<Enrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    // ある年度の在籍（その年度に在籍していなければ null）
    // enrollments を読み込み済みならそれを使うので、一覧で with() しておけば SQL は増えない
    public function enrollmentFor(AcademicYear $year): ?Enrollment
    {
        return $this->enrollments->firstWhere('academic_year_id', $year->id);
    }

    // 今年度の在籍（今年度に在籍していなければ null）
    // 今のクラスは $student->currentEnrollment?->schoolClass、出席番号は ->attend_number
    /** @return HasOne<Enrollment, $this> */
    public function currentEnrollment(): HasOne
    {
        return $this->hasOne(Enrollment::class)->where('academic_year_id', AcademicYear::current()?->id);
    }
}
