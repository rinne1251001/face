<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ConfirmReviews;
use App\Actions\Attendance\ManualChange;
use App\Enums\AttendanceStatus;
use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Concerns\ReportsManualChanges;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Concerns\UsesClock;
use App\Http\Controllers\Controller;
use App\Http\Requests\DateQueryRequest;
use App\Http\Requests\Teacher\ReviewAttendanceRequest;
use App\Http\Requests\Teacher\SubjectAttendanceRequest;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Services\CheckinWindow;
use App\Services\LessonClosing;
use App\Services\LessonRoster;
use App\Services\PastClass;
use App\Services\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 担当授業の出席一覧と、教師による手動での出席登録（表の select で変えて「反映」）
// 判定に使う「いま」は、1回のリクエストで1回だけ取る（$now。今日は $now の 0 時。UsesClock）。担任のクラスの表（ClassController）と同じ
//   受付が終わった時限か・未来の日か・読み取り専用の年度か・入力の日付が今日までか を、すべてこの時刻で決める
// 表に出す生徒と、変えてよいセル（その時限を受ける生徒か）は LessonRoster で決める（先生の受付・教室のカメラの受付と同じ判定）
//   出欠の記録がある時限・生徒は、いまの時間割や受講生になくても出す（あとから時間割の曜日を変えた・受講をやめた。rosterFor()）
class AttendanceController extends Controller
{
    use CurrentTeacher; // currentTeacher()（ログイン中の教師）
    use ReportsManualChanges; // withChangeResult()（表から変えた結果を、先生に知らせる）
    use UsesAcademicYear; // ensureEditable()・ensureDateEditable()（読み取り専用の年度の出席は変更させない。担任のクラスの表と同じ）
    use UsesClock; // now()・day()

    public function __construct(
        protected readonly ClockInterface $clock, // いまの時刻（テストでは、固定した時計を結びつけられる。UsesClock::now() が読む）
        private readonly LessonRoster $roster,    // この時限にこの授業を受ける生徒
    ) {}

    // 授業の出席一覧（?date=2026-10-05 で日付を指定。省略すると今日）
    //   その日のこの授業の時限を、すべて列に並べる（3〜5限の授業なら 3限・4限・5限 の3列）
    //   時限は、いまの時間割の時限と、出欠の記録がある時限（分析の「これまでの出席」と同じ。AttendanceStats::lessonCells()）
    public function attendance(DateQueryRequest $request, Subject $subject, SchoolCalendar $calendar, LessonClosing $closing): View
    {
        // 担当の授業かは、ルートの ->can('manageAttendance', 'subject')（SubjectPolicy）で確かめ済み
        $now = $this->now(); // このリクエストの「今」は1回だけ取る
        $today = $now->startOfDay();

        $date = $request->filled('date') ? self::day($request->string('date')->toString()) : $today; // ?date= の形は DateQueryRequest で確かめてある
        $year = $subject->academicYear; // 生徒のクラスは、この授業の年度の在籍で決まる

        $view = [
            'subject' => $subject,
            'date' => $date,
            'isToday' => $date->equalTo($today),
            'dayNote' => $calendar->dayNote($date),
            'dayLabel' => Subject::DAYS[$date->dayOfWeekIso],
            // 「前の授業」「次の授業」で移る日（この授業がある、いちばん近い日。なければ null）
            'prevLessonDate' => $this->nearestLessonDate($subject, $date, -1, $calendar),
            'nextLessonDate' => $this->nearestLessonDate($subject, $date, 1, $calendar),
        ];

        // 「生徒ID-時限」 => 出席記録
        $attendances = $subject->attendances()
            ->with('teacher')
            ->where('date', $date->toDateString())
            ->get()
            ->keyBy(fn (Attendance $attendance) => "{$attendance->student_id}-{$attendance->period}");

        // その日にこの授業がなく（祝日・休校・曜日違い・期間の外）、出欠の記録もないときは、日付の切り替えと注意だけを出す
        //   時限は LessonRoster（受付と同じキャッシュ）から読む。表の時限と、セルを変えてよいかの判定がずれないように
        $timetable = $this->roster->periodsOn($subject, $date);
        if ($timetable === [] && $attendances->isEmpty()) {
            return view('teacher.subjects.attendance', $view + ['hasLesson' => false]);
        }

        ['students' => $students, 'periods' => $periods, 'takes' => $takes, 'away' => $away] = $this->rosterFor($subject, $date, $attendances);

        // 時限ごとの、受付時間と人数
        //   記録がない生徒を「欠席」として扱うのは、受付が終わったコマで、記録が1件以上あるとき
        //   受付が終わったか：カメラ・先生の受付と、出席URL（あれば）の受付が、どちらも終わった（LessonClosing。分析と同じ）
        //   （記録が1件もないコマは、受付をしていない（休講・まだ出欠を取っていない）とみなして「未記録」のまま。分析の数え方と同じ）
        $summaries = [];
        foreach ($periods as $period) {
            $window = CheckinWindow::for($date, $period);
            $records = $attendances->where('period', $period);
            $absentIfMissing = $records->isNotEmpty() && $closing->hasClosed($subject->id, $date, $period, $now);

            // 人数は、この時限を受ける生徒で数える（記録がない生徒は、欠席か未記録）
            $taking = $students->filter(fn (Student $student) => $takes[$student->id][$period]);
            $missing = $taking->reject(fn (Student $student) => $attendances->has("{$student->id}-{$period}"))->count();
            $counts = collect(AttendanceStatus::labels())->map(fn ($label, $status) => $records->where('status', $status)->count())->all();
            $counts['absent'] += $absentIfMissing ? $missing : 0;
            $counts[AttendanceStatus::UNRECORDED] = $absentIfMissing ? 0 : $missing;

            $summaries[$period] = [
                'window' => $window,                   // 受付時間（画面に表示する）
                'absentIfMissing' => $absentIfMissing, // 記録がない生徒を「欠席（記録なし）」と表示する
                'counts' => $counts,
                'taking' => $taking->count(),          // この時限を受ける生徒の数
            ];
        }

        // 読み取り専用の年度（授業の年度・その日を含む年度）。どちらも編集できれば null
        $lockedYear = collect([$year, AcademicYear::containing($date)])
            ->first(fn (?AcademicYear $y): bool => $y !== null && ! $y->isEditable($today));

        return view('teacher.subjects.attendance', $view + [
            'hasLesson' => true,
            'year' => $year,
            'periods' => $periods,
            // いまの時間割にない時限（あとから曜日や時限を変えた、手動で記録しただけ など。出欠の記録があるので出している）
            'offTimetable' => array_values(array_diff($periods, $timetable)),
            'students' => $students,
            'takes' => $takes, // [生徒ID][時限] => その時限を受けるか（授業変更で受けないクラスの生徒は false）
            'away' => $away,   // その日に休学中・退学済みで、表に出していない受講生
            'attendances' => $attendances,
            'summaries' => $summaries,
            // 確認が必要な打刻（回線が切れていて、あとから届いたもの など）の ID。表のセルにも印を付ける
            //   「確認済みにする」では、この ID を送る（画面を開いたあとで届いた打刻まで、確認済みにしないため）
            'reviewIds' => $attendances->filter(fn (Attendance $attendance): bool => $attendance->needs_review)->pluck('id')->values()->all(),
            // 出欠を変更できないときの理由（null なら変更できる）
            //   読み取り専用の年度は、授業の年度と、その日を含む年度の両方で見る（update()・review() と同じ。担任のクラスの表と同じ）
            'lockReason' => match (true) {
                $date->greaterThan($today) => '未来の日付は表示のみです（出席は登録できません）。',
                $lockedYear !== null => "{$lockedYear->label}は読み取り専用のため、表示のみです（出席は変更できません）。",
                default => null,
            },
            // 表の選択肢（値 => 表示）。未記録（AttendanceStatus::UNRECORDED）の表示は、時限ごとに画面で決める
            'statusOptions' => AttendanceStatus::tableOptions(),
            // 今日なら「出席を取る」の時限：受付中か、次に受付が始まる時限（全部終わっていれば最後の時限）
            //   いまの時間割にない時限は受付できないので、除く（1つもなければ null … ボタンを出さない）
            'checkinPeriod' => collect($timetable)->first(fn (int $period) => ! $summaries[$period]['window']->hasClosed($now)) ?? collect($timetable)->last(),
        ]);
    }

    // 遅れて届いた打刻（needs_review）を、まとめて確認済みにする（この授業・この日の、画面に「要確認」と出ていた分。出欠は変えない）
    //   出欠が違っていたときは、表で変えて「反映」する（そのときも印は外れる）
    //   入力のチェック（日付は今日まで・画面に出ていた記録の ID）は ReviewAttendanceRequest
    public function review(ReviewAttendanceRequest $request, Subject $subject, ConfirmReviews $confirmReviews): RedirectResponse
    {
        // 担当の授業かは、ルートの ->can('manageAttendance', 'subject')（SubjectPolicy）で確かめ済み
        $teacher = $this->currentTeacher($request);
        $today = $request->today(); // このリクエストの「今日」（入力の日付の確認と同じ。読み取り専用の年度の判定に使う）
        $date = $request->attendanceDate();

        // 読み取り専用の年度は変更させない（授業の年度と、その日を含む年度の両方。担任のクラスの表と同じ）
        $this->ensureEditable($subject->academicYear, $today);
        $this->ensureDateEditable($date, $today);

        $count = $confirmReviews->handle(
            Attendance::query()->where('subject_id', $subject->id)->where('date', $date->toDateString()),
            $request->attendanceIds(),
            $teacher,
        );

        return redirect()
            ->route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $date->toDateString()])
            ->with('status', $count > 0 ? "要確認の打刻を{$count}件、確認済みにしました。" : '確認済みにする打刻はありませんでした。');
    }

    // 表から出欠をまとめて変更する（変更したセルだけが送られてくる）
    //   statuses[生徒ID][時限] = present / absent / excused / late、または未記録（AttendanceStatus::UNRECORDED。記録を消して未記録に戻す）
    //   入力のチェック（日付は今日まで・出欠の値）は SubjectAttendanceRequest
    public function update(SubjectAttendanceRequest $request, Subject $subject, ApplyManualChanges $applyChanges): RedirectResponse
    {
        // 担当の授業かは、ルートの ->can('manageAttendance', 'subject')（SubjectPolicy）で確かめ済み
        $teacher = $this->currentTeacher($request);
        $today = $request->today(); // このリクエストの「今日」（入力の日付の確認と同じ。読み取り専用の年度の判定に使う）
        $date = $request->attendanceDate();

        // 読み取り専用の年度の出席は変更させない（授業の年度と、その日を含む年度の両方。担任のクラスの表と同じ）
        $this->ensureEditable($subject->academicYear, $today);
        $this->ensureDateEditable($date, $today);

        // 変更してよいセル（$takes で許可されている生徒×時限）だけを ManualChange に変換する
        //   出欠の記録がある時限・生徒も、表に出しているので変えてよい
        $recorded = $subject->attendances()->where('date', $date->toDateString())->get(['id', 'student_id', 'period']);
        ['takes' => $takes] = $this->rosterFor($subject, $date, $recorded);
        $changes = [];
        foreach ($request->statuses() as $studentId => $byPeriod) {
            foreach ($byPeriod as $period => $status) {
                $sid = (int) $studentId;
                $per = (int) $period;

                if (! ($takes[$sid][$per] ?? false)) {
                    throw ValidationException::withMessages([
                        'statuses' => 'この日の表にない生徒・時限が含まれていたため、反映しませんでした。表が変わっています。確認してから、もう一度反映してください。',
                    ]);
                }

                $changes[] = new ManualChange(
                    studentId: $sid,
                    subjectId: $subject->id,
                    period: $per,
                    status: AttendanceStatus::fromForm((string) $status),
                    expected: $request->shownStatus($sid, $per),
                );
            }
        }

        // 実際のロック・更新・監査ログ記録はアクションに委譲する
        // 画面を開いたあとで記録が変わっていたセルは反映されないので、先生に知らせる（withChangeResult()）
        $result = $applyChanges->handle($changes, $teacher, $date);

        return $this->withChangeResult(
            redirect()->route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $date->toDateString()]),
            $result,
        );
    }

    // $date より前（$step = -1）か後（$step = 1）で、この授業がある、いちばん近い日（なければ null）
    //   祝日・休校・振替・変則授業・クラスの授業変更も反映する（periodsOn と同じ）
    //   いまの時間割では授業がなくても、出欠の記録がある日には移れる（あとから時間割の曜日を変えた）
    //   探すのは、この授業の年度の中だけ（授業の期間の外でも、振替や授業変更で授業がある日があるため、年度の期間で探す）
    //   CarbonImmutable の addDays() は新しい日付を返す（元の日付は変わらない）ので、ループでは $day に入れ直す
    private function nearestLessonDate(Subject $subject, CarbonImmutable $date, int $step, SchoolCalendar $calendar): ?CarbonImmutable
    {
        $year = $subject->academicYear;
        if ($year === null) {
            return null; // 年度のない授業（年度を消すと消えるので、ふつうはない）
        }
        $first = CarbonImmutable::instance($year->start_date)->startOfDay();
        $last = CarbonImmutable::instance($year->end_date)->startOfDay();
        $calendar->preload($first, $last); // 1日ずつ SQL を出さないように、年度の休校・振替などをまとめて読み込む
        $recorded = array_fill_keys($this->recordedDays($subject, $first, $last), true);

        // 年度の外の日を見ているときは、年度の端から探し始める
        $day = $date->addDays($step);
        if ($step > 0 && $day->lt($first)) {
            $day = $first;
        }
        if ($step < 0 && $day->gt($last)) {
            $day = $last;
        }

        for (; $day->between($first, $last); $day = $day->addDays($step)) {
            if (isset($recorded[$day->toDateString()]) || $subject->periodsOn($day) !== []) {
                return $day;
            }
        }

        return null;
    }

    /** @return list<string> この授業の出欠の記録がある日（'Y-m-d'） */
    private function recordedDays(Subject $subject, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values($subject->attendances()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->distinct()
            ->pluck('date')
            ->map(static fn (mixed $date): string => is_string($date) ? substr($date, 0, 10) : '')
            ->all());
    }

    // その日の表の生徒と時限（画面の表示と、変更してよいセルの確認の両方で使う）
    //   だれがどの時限を受けるかは LessonRoster で決める（先生の受付・教室のカメラの受付と同じ判定。ここでは書かない）
    //   出欠の記録（$recorded）がある時限・生徒は、いまの時間割・受講生になくても出す（出さないと、見ることも直すこともできない）
    //     ・いまの時間割にない時限 … その日の受講生全員を出す（分析の数え方と同じ。どのクラスの時限だったかは、もうわからないため）
    //     ・いまは受けていない生徒 … 記録がある時限だけを出す（受講をやめた日の、やめる前の打刻 など）。休学中・退学済みの生徒は出さない
    //   students … その日の時限を1つ以上受ける受講生（クラス名の順 → 学籍番号の順。クラスが未定の生徒は最後）
    //   periods  … その日のこの授業の時限（授業も記録もなければ空）
    //   takes    … [生徒ID][時限] => その時限を受けるか（授業変更で、その時限にこの授業を受けないクラスの生徒は false）
    //   away     … その日に休学中・退学済みで、通っていればどれかの時限を受けていた受講生（students と takes には入れない＝表に出さず、出欠も変えられない）
    /**
     * @param  Collection<array-key, Attendance>  $recorded  その日の、この授業の出欠の記録
     * @return array{students: Collection<int, Student>, periods: list<int>, takes: array<int, array<int, bool>>, away: Collection<int, Student>}
     */
    private function rosterFor(Subject $subject, CarbonImmutable $date, Collection $recorded): array
    {
        $timetable = $this->roster->periodsOn($subject, $date);
        $periods = array_values(array_unique([...$timetable, ...array_values($recorded->map(static fn (Attendance $attendance): int => $attendance->period)->all())]));
        sort($periods);

        $takers = [];   // 時限 => [生徒ID => クラスID]
        $awayIds = [];
        foreach ($periods as $period) {
            $planned = in_array($period, $timetable, true);
            $takers[$period] = $planned ? $this->roster->takersOn($subject, $date, $period) : $this->roster->studentsOn($subject, $date);
            $awayIds += $planned ? $this->roster->awayTakersOn($subject, $date, $period) : $this->roster->awayOn($subject, $date);
        }
        $away = $this->roster->awayOn($subject, $date);
        foreach ($recorded as $attendance) {
            if (! array_key_exists($attendance->student_id, $away)) {
                $takers[$attendance->period] += [$attendance->student_id => null];
            }
        }

        $takes = [];
        foreach ($takers as $period => $students) {
            foreach (array_keys($students) as $studentId) {
                $takes[$studentId] = ($takes[$studentId] ?? []) + array_fill_keys($periods, false);
                $takes[$studentId][$period] = true;
            }
        }

        return [
            'students' => $this->studentsInTableOrder($subject, $date, array_keys($takes)),
            'periods' => $periods,
            'takes' => $takes,
            'away' => $this->studentsInTableOrder($subject, $date, array_keys($awayIds)),
        ];
    }

    // 生徒を、表の順（クラス名の順 → 学籍番号の順。クラスが未定の生徒は最後）に読む
    //   この授業の年度の在籍（クラス）も一緒に読み込む（画面の $student->enrollmentFor($year) で使う。SQL は増えない）
    //   クラスは、その日のクラスにする（年度の途中でクラスを替えた生徒は、替える前の日なら前のクラス。PastClass）
    /**
     * @param  list<int>  $ids
     * @return Collection<int, Student>
     */
    private function studentsInTableOrder(Subject $subject, CarbonImmutable $date, array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        $students = Student::query()
            ->whereKey($ids)
            ->with(['enrollments' => fn ($e) => $e->where('academic_year_id', $subject->academic_year_id)->with('schoolClass')])
            ->get();

        // クラスを替えた生徒がいれば、読み込んだ在籍のクラスを、その日のクラスに差し替える（画面に出すだけ。保存はしない）
        $past = PastClass::ofStudents($ids, $subject->academic_year_id);
        if ($past !== []) {
            $onDay = PastClass::classesOn(array_fill_keys(array_keys($past), null), $past, $date->toDateString());
            $classes = SchoolClass::query()->whereKey(array_values(array_filter($onDay)))->get()->keyBy('id');
            foreach ($students as $student) {
                $class = $classes->get($onDay[$student->id] ?? 0);
                if ($class !== null) {
                    $student->enrollments->first()?->setRelation('schoolClass', $class);
                }
            }
        }

        return $students
            ->sortBy(fn (Student $student) => [
                $student->enrollments->first()?->schoolClass->name ?? "\u{FFFF}", // 読み込んだのはこの年度の在籍だけ
                $student->student_number,
            ])
            ->values();
    }
}
