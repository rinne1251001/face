<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\TimetableObserver;
use App\Services\SchoolCalendar;
use App\Services\TakingPeriod;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

// 授業。曜日と時限は subject_schedules に分けてあるので、週に何回あっても1つの授業として扱える
#[ObservedBy([TimetableObserver::class])]
class Subject extends Model
{
    // 曜日の番号（Carbon の dayOfWeekIso と同じ：1=月 … 7=日）
    public const DAYS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

    protected $fillable = ['academic_year_id', 'name', 'grade', 'rooms_by_class', 'start_date', 'end_date'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', // Carbon（日付）として扱える
            'end_date' => 'date',
            'academic_year_id' => 'integer',
            'grade' => 'integer',
            'rooms_by_class' => 'boolean', // 「教室と担当教師」を、選んだクラスごとに決めるか（false なら、クラスが混ざった授業）
        ];
    }

    // 授業を行う曜日と時限：いまの時間割（月曜→日曜の順）
    //   画面に出す・編集するのはこれ。ある日の時間割は scheduleOn()（年度の途中で変えたら、過去の日は前の時間割）
    /** @return HasMany<SubjectSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(SubjectSchedule::class)->where('subject_schedules.ends_on', TakingPeriod::NO_END)->orderBy('day_of_week');
    }

    // 前の時間割（年度の途中で曜日・時限を変えたとき、変える前の行。古い順）
    //   ある日の授業を調べる画面では、schedules と一緒に読み込んでおく（読み込んでいなければ、使うときに授業ごとに SQL が出る）
    /** @return HasMany<SubjectSchedule, $this> */
    public function pastSchedules(): HasMany
    {
        return $this->hasMany(SubjectSchedule::class)->where('subject_schedules.ends_on', '<', TakingPeriod::NO_END)->orderBy('starts_on')->orderBy('day_of_week');
    }

    // どの年度の授業か
    /** @return BelongsTo<AcademicYear, $this> */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    // 受講生（いまも受けている生徒。受講をやめた生徒は入らない。student_subject の ends_on を決めていない行）
    //   ある日に受けている生徒は LessonRoster、やめた生徒も含めた全員は everStudents()（受講の期間は TakingPeriod）
    //   足す・外すのは App\Actions\Roster\ChangeTaking（attach()・detach()・sync() は使わない）
    //   受付・出席一覧・人数・分析で「受講生」として扱うのは、このうち授業の年度に在籍している生徒だけ
    //     1つの授業の生徒を読むとき … $subject->students()->enrolledIn($subject->academic_year_id)（Student::scopeEnrolledIn()）
    //     授業の一覧で数えるとき   … withCount(['students' => Subject::enrolledStudentsOnly()])
    //     受付・出席一覧の判定      … LessonRoster
    /** @return BelongsToMany<Student, $this> */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class)->wherePivot('ends_on', TakingPeriod::NO_END);
    }

    // この授業を受けたことがある生徒（受講をやめた生徒も。やめてまた始めた生徒は2回出る）
    /** @return BelongsToMany<Student, $this> */
    public function everStudents(): BelongsToMany
    {
        return $this->belongsToMany(Student::class)->withPivot('starts_on', 'ends_on');
    }

    /**
     * 授業のクエリで受講生を数える・絞るときの条件：授業の年度に在籍している生徒だけ
     *   使い方：Subject::query()->withCount(['students' => Subject::enrolledStudentsOnly()])
     *           $query->whereHas('students', Subject::enrolledStudentsOnly(), '>=', 21)
     *   外側のクエリの subjects.academic_year_id と比べるので、subjects から始めたクエリの中だけで使う
     *   （1つの授業の生徒を読むときは、$subject->students()->enrolledIn($subject->academic_year_id)）
     *
     * @return Closure(Builder<Student>): void
     */
    public static function enrolledStudentsOnly(): Closure
    {
        return static function (Builder $students): void {
            $students->whereHas('enrollments', static fn (Builder $enrollment) => $enrollment
                ->whereColumn('enrollments.academic_year_id', 'subjects.academic_year_id'));
        };
    }

    // 授業の画面で選んだクラス（0個以上）。選んだクラスの生徒は、保存のときに students() にも入る
    /** @return BelongsToMany<SchoolClass, $this> */
    public function schoolClasses(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class);
    }

    /** @return BelongsToMany<Teacher, $this> */
    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(Teacher::class);
    }

    /** @return HasMany<Attendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    // 1日の最大時限（config/school.php に書いた時限の数。フォームの選択肢やバリデーションに使う）
    public static function maxPeriod(): int
    {
        return count(config()->array('school.periods'));
    }

    // 時間割の順（いちばん早い曜日・時限の順 → 授業名の順）に並べる
    // 使い方：Subject::orderBySchedule()->get()
    /** @param Builder<Subject> $query */
    public function scopeOrderBySchedule(Builder $query): void
    {
        $query->orderBy(
            SubjectSchedule::selectRaw('min(day_of_week * 100 + period_start)')
                ->whereColumn('subject_schedules.subject_id', 'subjects.id')
                ->where('subject_schedules.ends_on', TakingPeriod::NO_END) // いまの時間割
        )->orderBy('name');
    }

    // ある曜日に授業がある授業だけ
    // 使い方：Subject::onDay(today()->dayOfWeekIso)->get()
    /** @param Builder<Subject> $query */
    public function scopeOnDay(Builder $query, int $dayOfWeek): void
    {
        $query->whereHas('schedules', fn ($q) => $q->where('day_of_week', $dayOfWeek));
    }

    // 変則授業（日付を指定して行う授業）
    /** @return HasMany<SpecialClass, $this> */
    public function specialClasses(): HasMany
    {
        return $this->hasMany(SpecialClass::class)->orderBy('date');
    }

    // 授業の期間（開始日〜終了日）の中の日か
    // 開始日・終了日がまだ登録されていないあいだは、年度の期間を使う（ほかの年度の日に授業が出ないように）
    // 日付だけで比べる（時刻付きの「今」を渡されても、終了日の当日を期間内にする）
    public function isInTerm(CarbonInterface $date): bool
    {
        $day = $date->toDateString();
        $start = ($this->start_date ?? $this->academicYear?->start_date)?->toDateString();
        $end = ($this->end_date ?? $this->academicYear?->end_date)?->toDateString();

        return $start !== null && $end !== null && $start <= $day && $day <= $end; // 授業には必ず年度がある（外部キー）ので、null にはならない
    }

    // ある日の、毎週の時間割（授業がない日は null）。年度の途中で時間割を変えた授業は、その日に使っていた時間割
    // 祝日・休校の日は null、振替の日は「登録した日付の時間割」になる（SchoolCalendar が決める）
    public function scheduleOn(CarbonInterface $date): ?SubjectSchedule
    {
        $source = app(SchoolCalendar::class)->timetableDate($date);

        // 授業の期間も、時間割の日付で判定する
        // （例：前期の授業の振替を、後期に入ってから行う日も、前期の授業になる）
        if ($source === null || ! $this->isInTerm($source)) {
            return null;
        }

        return $this->weeklyScheduleOn($source);
    }

    // その日付の曜日の時間割（休校・祝日・授業の期間は見ない。授業がない曜日は null）
    //   年度の途中で時間割を変えた授業は、その日に使っていた時間割から探す
    //   時間割は、変えるときに全部の曜日をまとめて入れ替えるので、いまの時間割の期間に入っている日なら、前の時間割は見ない
    private function weeklyScheduleOn(CarbonInterface $source): ?SubjectSchedule
    {
        $day = $source->toDateString();
        $current = $this->schedules->filter(static fn (SubjectSchedule $schedule): bool => $schedule->isUsedOn($day));
        $used = $current->isNotEmpty()
            ? $current
            : $this->pastSchedules->filter(static fn (SubjectSchedule $schedule): bool => $schedule->isUsedOn($day));

        return $used->firstWhere('day_of_week', $source->dayOfWeekIso);
    }

    // ある日が授業の期間の外のときの、曜日で決まる時限（授業の期間の中の日・授業がない曜日・祝日・休校・授業の年度の外の日は空）
    //   前期の授業の補講を後期にするときなどに、出席URLを使えるようにするため（App\Services\Checkin\LessonGate::hasRemoteLesson()）
    //   ほかの画面・受付では、授業の期間の外の日に授業はない（periodsOn()）
    /** @return list<int> */
    public function periodsOutsideTermOn(CarbonInterface $date): array
    {
        $day = $date->toDateString();
        $year = $this->academicYear;
        if ($year === null || $day < $year->start_date->toDateString() || $day > $year->end_date->toDateString()) {
            return [];
        }

        $source = app(SchoolCalendar::class)->timetableDate($date);
        if ($source === null || $this->isInTerm($source)) {
            return [];
        }

        return $this->weeklyScheduleOn($source)?->periods() ?? [];
    }

    // ある日の変則授業（なければ null）
    public function specialClassOn(CarbonInterface $date): ?SpecialClass
    {
        return app(SchoolCalendar::class)->specialClassesOn($date)->get($this->id);
    }

    // ある日の、予定どおりの時限の一覧（毎週の時間割 ＋ 変則授業。クラスごとの授業変更は入れない）
    /** @return list<int> */
    public function plannedPeriodsOn(CarbonInterface $date): array
    {
        $periods = array_values(array_unique([
            ...($this->scheduleOn($date)?->periods() ?? []),
            ...($this->specialClassOn($date)?->periods() ?? []),
        ]));
        sort($periods);

        return $periods;
    }

    /** @var list<int>|null SubjectClassMap が SQL 1本で求めて入れた、受講生のクラス（null なら classIds() が受講生から求める） */
    private ?array $knownClassIds = null;

    // 受講生のクラスを、外で求めた値にする（App\Services\SubjectClassMap::apply() が使う）
    //   授業が多い画面で、受講生と在籍（students.enrollments）のモデルを読み込まずに済む
    /** @param list<int> $classIds */
    public function useClassIds(array $classIds): static
    {
        $ids = array_values(array_unique(array_map('intval', $classIds)));
        sort($ids);
        $this->knownClassIds = $ids;

        return $this;
    }

    // この授業を受けている生徒のクラス（クラスIDの一覧）
    // 生徒のクラスは、この授業の年度の在籍で決まる。クラスが未定の生徒は数えない
    /** @return list<int> */
    public function classIds(): array
    {
        if ($this->knownClassIds !== null) {
            return $this->knownClassIds;
        }

        // 受講生と、その在籍を読み込む（読み込み済みなら SQL は増えない）
        $this->loadMissing('students.enrollments');

        return array_values($this->students
            ->map(fn (Student $student) => $student->enrollments->firstWhere('academic_year_id', $this->academic_year_id)?->school_class_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->all());
    }

    // ある日の、この授業に関係するクラスごとの授業変更
    /** @return Collection<int, ClassLessonChange> */
    public function lessonChangesOn(CarbonInterface $date): Collection
    {
        return app(SchoolCalendar::class)->lessonChangesOn($date)
            ->filter(fn (ClassLessonChange $change) => $change->from_subject_id === $this->id || $change->to_subject_id === $this->id)
            ->values();
    }

    // ある日・ある時限に、この授業を受けるクラス（クラスごとの授業変更を反映したもの）
    //   予定どおりの時限なら、受講生のクラスから「やめた」クラスを除き、「代わりにする」クラスを加える
    /** @return list<int> */
    public function classIdsOn(CarbonInterface $date, int $period): array
    {
        $removed = [];
        $added = [];
        foreach ($this->lessonChangesOn($date) as $change) {
            if (! $change->coversPeriod($period)) {
                continue;
            }
            if ($change->from_subject_id === $this->id) {
                $removed[] = $change->school_class_id;
            }
            if ($change->to_subject_id === $this->id) {
                $added[] = $change->school_class_id;
            }
        }
        $planned = in_array($period, $this->plannedPeriodsOn($date), true) ? $this->classIds() : [];

        $ids = array_values(array_unique([...array_diff($planned, $removed), ...$added]));
        sort($ids);

        return $ids;
    }

    // ある日の時限の一覧（例：水曜なら [3, 4, 5]）。授業がない日は空
    // 毎週の時間割 ＋ 変則授業 に、クラスごとの授業変更を反映する
    //   ・受けている全てのクラスがやめた時限は、なくなる
    //   ・どこかのクラスが代わりにこの授業をする時限は、増える
    /** @return list<int> */
    public function periodsOn(CarbonInterface $date): array
    {
        $periods = [];
        foreach ($this->plannedPeriodsOn($date) as $period) {
            // 受講生がいない授業は、どのクラスの授業か決められないので、予定どおり残す
            if ($this->classIds() === [] || $this->classIdsOn($date, $period) !== []) {
                $periods[] = $period;
            }
        }
        foreach ($this->lessonChangesOn($date)->where('to_subject_id', $this->id) as $change) {
            array_push($periods, ...$change->periods());
        }

        $periods = array_values(array_unique($periods));
        sort($periods);

        return $periods;
    }

    // 出席を取れる時限の一覧
    // その日が授業の曜日ならその日の時限。違う曜日（振替など）なら、この授業のどれかの時限を選べるようにする
    /** @return list<int> */
    public function periodsFor(CarbonInterface $date): array
    {
        $periods = $this->periodsOn($date);
        if ($periods === []) {
            $periods = range(1, self::maxPeriod()); // 変則授業だけの授業は、どの時限でも選べる
        }

        return $periods;
    }

    // 画面の ?period= の値を、その日の時限にそろえる（おかしな値や指定なしなら最初の時限）
    public function periodOrFirst(mixed $period, CarbonInterface $date): int
    {
        $periods = $this->periodsFor($date);
        $period = is_numeric($period) ? (int) $period : 0;

        return in_array($period, $periods, true) ? $period : ($periods[0] ?? 1);
    }

    // 画面表示用：「月曜 1限・水曜 3〜5限」（$subject->schedule_label で使える）
    /** @return Attribute<string, never> */
    protected function scheduleLabel(): Attribute
    {
        return Attribute::make(get: fn () => $this->schedules->pluck('label')->implode('・') ?: '不定期');
    }

    // 画面表示用：「月・水」（$subject->days_label で使える）
    /** @return Attribute<string, never> */
    protected function daysLabel(): Attribute
    {
        return Attribute::make(get: fn () => $this->schedules
            ->map(fn ($schedule) => self::DAYS[$schedule->day_of_week] ?? '?')
            ->implode('・'));
    }

    // 画面表示用：「4月1日 - 9月30日」（$subject->term_label で使える。授業一覧の「期間」の欄と、期間の絞り込みの選択肢）
    // 開始日・終了日がどちらも空なら「通年」（年度の間ずっと）。片方だけ空なら、その側は書かない
    /** @return Attribute<string, never> */
    protected function termLabel(): Attribute
    {
        return Attribute::make(get: fn () => $this->start_date === null && $this->end_date === null
            ? '通年'
            : $this->start_date?->format('n月j日').' - '.$this->end_date?->format('n月j日'));
    }
}
