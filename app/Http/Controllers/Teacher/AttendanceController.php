<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Actions\Attendance\ApplyManualChanges;
use App\Actions\Attendance\ConfirmReviews;
use App\Actions\Attendance\ManualChange;
use App\Enums\AttendanceStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Models\Attendance;
use App\Models\Student;
use App\Models\StudentLeave;
use App\Models\Subject;
use App\Services\CheckinWindow;
use App\Services\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

// 担当授業の出席一覧と、教師による手動での出席登録（表の select で変えて「反映」）
class AttendanceController extends Controller
{
    use UsesAcademicYear; // ensureEditable()（読み取り専用の年度の出席は変更させない）

    // 表の選択肢の順（未記録の「none」は先頭に別で出す。担任のクラスの表と同じ順）
    private const STATUS_ORDER = ['present', 'absent', 'excused', 'late'];

    // 授業の出席一覧（?date=2026-10-05 で日付を指定。省略すると今日）
    //   その日のこの授業の時限を、すべて列に並べる（3〜5限の授業なら 3限・4限・5限 の3列）
    public function attendance(Request $request, Subject $subject, SchoolCalendar $calendar): View
    {
        // 担当の授業かは、ルートの ->can('manageAttendance', 'subject')（SubjectPolicy）で確かめ済み
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = Carbon::parse($request->query('date', today()->toDateString()));
        $year = $subject->academicYear; // 生徒のクラスは、この授業の年度の在籍で決まる

        $view = [
            'subject' => $subject,
            'date' => $date,
            'isToday' => $date->isToday(),
            'dayNote' => $calendar->dayNote($date),
            'dayLabel' => Subject::DAYS[$date->dayOfWeekIso],
            // 「前の授業」「次の授業」で移る日（この授業がある、いちばん近い日。なければ null）
            'prevLessonDate' => $this->nearestLessonDate($subject, $date, -1, $calendar),
            'nextLessonDate' => $this->nearestLessonDate($subject, $date, 1, $calendar),
        ];

        // その日にこの授業がない（祝日・休校・曜日違い・期間の外）ときは、日付の切り替えと注意だけを出す
        if ($subject->periodsOn($date) === []) {
            return view('teacher.subjects.attendance', $view + ['hasLesson' => false]);
        }

        ['students' => $students, 'periods' => $periods, 'takes' => $takes, 'away' => $away] = $this->rosterFor($subject, $date);

        // 「生徒ID-時限」 => 出席記録
        $attendances = $subject->attendances()
            ->with('teacher')
            ->where('date', $date->toDateString())
            ->whereIn('period', $periods)
            ->get()
            ->keyBy(fn (Attendance $attendance) => "{$attendance->student_id}-{$attendance->period}");

        // 時限ごとの、受付時間と人数
        //   記録がない生徒を「欠席」として扱うのは、受付が終わったコマで、記録が1件以上あるとき
        //   （記録が1件もないコマは、受付をしていない（休講・まだ出欠を取っていない）とみなして「未記録」のまま。分析の数え方と同じ）
        $summaries = [];
        foreach ($periods as $period) {
            $window = CheckinWindow::for($date, $period);
            $records = $attendances->where('period', $period);
            $absentIfMissing = $records->isNotEmpty() && $window->hasClosed(now());

            // 人数は、この時限を受ける生徒で数える（記録がない生徒は、欠席か未記録）
            $taking = $students->filter(fn (Student $student) => $takes[$student->id][$period]);
            $missing = $taking->reject(fn (Student $student) => $attendances->has("{$student->id}-{$period}"))->count();
            $counts = collect(AttendanceStatus::labels())->map(fn ($label, $status) => $records->where('status', $status)->count())->all();
            $counts['absent'] += $absentIfMissing ? $missing : 0;
            $counts['none'] = $absentIfMissing ? 0 : $missing;

            $summaries[$period] = [
                'window' => $window,                   // 受付時間（画面に表示する）
                'absentIfMissing' => $absentIfMissing, // 記録がない生徒を「欠席（記録なし）」と表示する
                'counts' => $counts,
                'taking' => $taking->count(),          // この時限を受ける生徒の数
            ];
        }

        return view('teacher.subjects.attendance', $view + [
            'hasLesson' => true,
            'year' => $year,
            'periods' => $periods,
            'students' => $students,
            'takes' => $takes, // [生徒ID][時限] => その時限を受けるか（授業変更で受けないクラスの生徒は false）
            'away' => $away,   // その日に休学中・退学済みで、表に出していない受講生
            'attendances' => $attendances,
            'summaries' => $summaries,
            // 確認が必要な打刻（回線が切れていて、あとから届いたもの）の数。表のセルにも印を付ける
            'reviewCount' => $attendances->filter(fn (Attendance $attendance): bool => $attendance->needs_review)->count(),
            // 出欠を変更できないときの理由（null なら変更できる）
            'lockReason' => match (true) {
                $date->isFuture() => '未来の日付は表示のみです（出席は登録できません）。',
                ! $year->isEditable() => "{$year->label}は読み取り専用のため、表示のみです（出席は変更できません）。",
                default => null,
            },
            // 表の選択肢（値 => 表示）。未記録（none）の表示は、時限ごとに画面で決める
            'statusOptions' => array_combine(self::STATUS_ORDER, array_map(fn ($key) => AttendanceStatus::from($key)->label(), self::STATUS_ORDER)),
            // 今日なら「出席を取る」の時限：受付中か、次に受付が始まる時限（全部終わっていれば最後の時限）
            'checkinPeriod' => collect($periods)->first(fn (int $period) => ! $summaries[$period]['window']->hasClosed(now())) ?? collect($periods)->last(),
        ]);
    }

    // 遅れて届いた打刻（needs_review）を、まとめて確認済みにする（この授業・この日の分。出欠は変えない）
    //   出欠が違っていたときは、表で変えて「反映」する（そのときも印は外れる）
    public function review(Request $request, Subject $subject, ConfirmReviews $confirmReviews): RedirectResponse
    {
        // 担当の授業かは、ルートの ->can('manageAttendance', 'subject')（SubjectPolicy）で確かめ済み
        $teacher = $request->user('teacher');
        $this->ensureEditable($subject->academicYear); // 読み取り専用の年度は変更させない

        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']]);

        $count = $confirmReviews->handle(
            Attendance::query()->where('subject_id', $subject->id)->where('date', $data['date']),
            $teacher,
        );

        return redirect()
            ->route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $data['date']])
            ->with('status', $count > 0 ? "要確認の打刻を{$count}件、確認済みにしました。" : '確認済みにする打刻はありませんでした。');
    }

    // 表から出欠をまとめて変更する（変更したセルだけが送られてくる）
    //   statuses[生徒ID][時限] = present / absent / excused / late、または none（記録を消して未記録に戻す）
    public function update(Request $request, Subject $subject, ApplyManualChanges $applyChanges): RedirectResponse
    {
        // 担当の授業かは、ルートの ->can('manageAttendance', 'subject')（SubjectPolicy）で確かめ済み
        $teacher = $request->user('teacher');
        $this->ensureEditable($subject->academicYear); // 読み取り専用の年度の出席は変更させない

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'statuses' => ['nullable', 'array'],
            'statuses.*' => ['array'],
            'statuses.*.*' => ['required', Rule::in([...array_keys(AttendanceStatus::labels()), 'none'])],
        ], [
            'date.before_or_equal' => '未来の日付の出席は、まだ登録できません。',
            'statuses.*.*.in' => '出欠の選び方が正しくありません。',
        ]);

        $date = CarbonImmutable::parse($data['date']);

        // 変更してよいセル（$takes で許可されている生徒×時限）だけを ManualChange に変換する
        ['takes' => $takes] = $this->rosterFor($subject, Carbon::instance($date));
        $changes = [];
        foreach ($data['statuses'] ?? [] as $studentId => $byPeriod) {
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
                    status: $status === 'none' ? null : AttendanceStatus::from((string) $status),
                );
            }
        }

        // 実際のロック・更新・監査ログ記録はアクションに委譲する
        $count = $applyChanges->handle($changes, $teacher, $date);

        return redirect()
            ->route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $date->toDateString()])
            ->with('status', $count > 0 ? "出欠を{$count}件変更しました。" : '変更はありませんでした。');
    }

    // $date より前（$step = -1）か後（$step = 1）で、この授業がある、いちばん近い日（なければ null）
    //   祝日・休校・振替・変則授業・クラスの授業変更も反映する（periodsOn と同じ）
    //   探すのは、この授業の年度の中だけ（授業の期間の外でも、振替や授業変更で授業がある日があるため、年度の期間で探す）
    private function nearestLessonDate(Subject $subject, Carbon $date, int $step, SchoolCalendar $calendar): ?Carbon
    {
        $year = $subject->academicYear;
        $calendar->preload($year->start_date, $year->end_date); // 1日ずつ SQL を出さないように、年度の休校・振替などをまとめて読み込む

        // 年度の外の日を見ているときは、年度の端から探し始める
        $day = $date->copy()->addDays($step);
        if ($step > 0 && $day->lt($year->start_date)) {
            $day = Carbon::instance($year->start_date);
        }
        if ($step < 0 && $day->gt($year->end_date)) {
            $day = Carbon::instance($year->end_date);
        }

        for (; $day->between($year->start_date, $year->end_date); $day->addDays($step)) {
            if ($subject->periodsOn($day) !== []) {
                return $day;
            }
        }

        return null;
    }

    // その日の表の生徒と時限（画面の表示と、変更してよいセルの確認の両方で使う）
    //   students … 受講生（クラス名の順 → 学籍番号の順。クラスが未定の生徒は最後）。その日の時限を1つも受けない生徒は出さない
    //   periods  … その日のこの授業の時限（授業がなければ空）
    //   takes    … [生徒ID][時限] => その時限を受けるか（授業変更で、その時限にこの授業を受けないクラスの生徒は false）
    //   away     … その日に休学中・退学済みの受講生（students と takes には入れない＝表に出さず、出欠も変えられない）
    /** @return array{students: Collection<int, Student>, periods: array<int, int>, takes: array<int, array<int, bool>>, away: Collection<int, Student>} */
    private function rosterFor(Subject $subject, Carbon $date): array
    {
        $year = $subject->academicYear;
        $periods = $subject->periodsOn($date);

        $students = $subject->students()
            // この授業の年度の在籍（クラス）も一緒に読み込む。$student->enrollmentFor($year) で使う
            ->with(['enrollments' => fn ($e) => $e->where('academic_year_id', $year->id)->with('schoolClass')])
            ->get()
            ->sortBy(fn (Student $student) => [
                $student->enrollmentFor($year)?->schoolClass->name ?? "\u{FFFF}", // ?? の左は、途中が null でもエラーにならない
                $student->student_number,
            ])
            ->values();

        // 時限ごとに、この授業を受けるクラス（空なら、クラスで分けない＝全員が受ける。クラスが未定の生徒はいつも受ける）
        $classIds = [];
        foreach ($periods as $period) {
            $classIds[$period] = $subject->classIdsOn($date, $period);
        }
        $takes = [];
        foreach ($students as $student) {
            $classId = $student->enrollmentFor($year)?->school_class_id;
            foreach ($periods as $period) {
                $takes[$student->id][$period] = $classId === null || $classIds[$period] === [] || in_array($classId, $classIds[$period], true);
            }
        }
        $students = $students->filter(fn (Student $student) => in_array(true, $takes[$student->id] ?? [], true))->values();

        // その日に休学中・退学済みの生徒は、表から外す
        $awayIds = StudentLeave::awayOn($date, array_values($students->map(static fn (Student $student): int => $student->id)->all()));
        [$away, $students] = $students->partition(fn (Student $student) => in_array($student->id, $awayIds, true));
        foreach ($awayIds as $id) {
            unset($takes[$id]);
        }

        return ['students' => $students->values(), 'periods' => $periods, 'takes' => $takes, 'away' => $away->values()];
    }
}