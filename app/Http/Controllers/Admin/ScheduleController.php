<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\ClassLessonChange;
use App\Models\SchoolClass;
use App\Models\SpecialClass;
use App\Models\Subject;
use App\Services\SchoolCalendar;
use App\Services\SubjectClassMap;
use App\Services\WeekTimetable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

// 時間割の確認と、休校・振替・変則授業の登録（管理者のみ）
// 祝日は自動で休みになるので、登録するのは学校独自の休み・振替・変則授業だけ
// 授業を受けるクラスは SubjectClassMap で SQL 1本で求める（受講生と在籍（students.enrollments）のモデルは読み込まない。
// 年度が増えても、何万もの生徒・在籍のモデルを作らないように）
class ScheduleController extends Controller
{
    use UsesAcademicYear; // ensureDateEditable()（読み取り専用の年度の日付は変更させない）

    // 休校・振替を、一度に登録できる日数（期間なら1年分まで）
    private const MAX_DAYS = 366;

    public function __construct(private readonly SubjectClassMap $classMap) {}

    // 1週間の時間割（?date=2026-11-09 でその日を含む週。省略すると今週）と、月のカレンダー
    // 月のカレンダーは ?month=2026-12 でその月。省略すると ?date= の日付（なければ今日）の月
    public function index(Request $request, SchoolCalendar $calendar, WeekTimetable $timetable): View|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }

        $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $monday = Carbon::parse($request->query('date', today()->toDateString()))->startOfWeek(Carbon::MONDAY);
        $month = $request->filled('month')
            ? Carbon::createFromFormat('!Y-m', (string) $request->query('month'))
            : Carbon::parse($request->query('date', today()->toDateString()))->startOfMonth();

        // 表示する週にかかる年度の授業だけを読む（3月末〜4月初めの週は2つの年度。先生のホームのカレンダーと同じ）
        //   academicYear … 授業の期間（前期・後期など）を調べるため
        //   授業変更でどのクラスの授業かは、SubjectClassMap が SQL 1本で求めて入れる（受講生と在籍のモデルは読み込まない）
        $sunday = $monday->copy()->addDays(6);
        $weekYearIds = AcademicYear::query()
            ->whereDate('start_date', '<=', $sunday)
            ->whereDate('end_date', '>=', $monday)
            ->pluck('id');
        $subjects = $this->classMap->apply(Subject::with(['academicYear', 'schedules'])
            ->whereIn('academic_year_id', $weekYearIds)
            ->orderBy('name')
            ->get());

        // 1週間の時間割の表（教師のホームのカレンダーと同じ WeekTimetable で作る）
        //   days … 表示する日（土日は授業があるときだけ）、grid … [時限][日付] の授業、lastPeriod … 最後の時限
        ['days' => $days, 'grid' => $grid, 'lastPeriod' => $lastPeriod] = $timetable->build($monday, $subjects);

        // 今日以降にかかる授業変更（移動・入れ替えの2行は1つにまとめる）
        $groupIds = ClassLessonChange::whereDate('date', '>=', today())->distinct()->pluck('group_id');
        $lessonChanges = ClassLessonChange::with(['schoolClass', 'fromSubject', 'toSubject'])
            ->whereIn('group_id', $groupIds)
            ->orderBy('id')
            ->get()
            ->groupBy('group_id')
            ->map(fn ($rows) => [
                'group_id' => (string) $rows->first()?->group_id,
                'date' => $rows->min('date'),
                'text' => ClassLessonChange::describeGroup($rows->values()),
                'note' => $rows->first()?->note,
            ])
            ->sortBy('date')
            ->values();

        return view('admin.schedules.index', [
            'monday' => $monday,
            // 月のカレンダー（今年の月は「11月」、ほかの年は「2027年1月」）
            'month' => $month,
            'monthLabel' => $month->year === today()->year ? $month->format('n月') : $month->format('Y年n月'),
            'monthCalendar' => $this->monthCalendar($month, $calendar),
            'isThisWeek' => $monday->isSameDay(today()->startOfWeek(Carbon::MONDAY)),
            'days' => $days,
            'grid' => $grid,
            'lastPeriod' => $lastPeriod,
            'maxPeriod' => Subject::maxPeriod(),
            // 今日以降に登録してある休校・振替と変則授業
            'calendarDays' => CalendarDay::whereDate('date', '>=', today())->orderBy('date')->get(),
            'lessonChanges' => $lessonChanges,
            'specialClasses' => SpecialClass::with('subject')
                ->whereDate('date', '>=', today())
                ->orderBy('date')
                ->orderBy('period_start')
                ->get(),
        ]);
    }

    // 月のカレンダー：その月を含む週（月曜〜日曜）を、1週ずつ並べる。前後の月の日も、その週の分だけ入れる
    /** @return array<int, array<int, array{date: Carbon, adjacent: bool, today: bool, state: string|null, note: string|null, title: string|null}>> */
    private function monthCalendar(Carbon $month, SchoolCalendar $calendar): array
    {
        $first = $month->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY);
        $last = $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY)->startOfDay();
        $calendar->preload($first, $last); // 日付ごとに SQL を出さないように、まとめて読み込んでおく

        $days = [];
        for ($date = $first->copy(); $date->lte($last); $date->addDay()) {
            $days[] = $this->calendarCell($date->copy(), $month, $calendar);
        }

        return array_chunk($days, 7);
    }

    // 月のカレンダーの1日分
    //   state … 'closed'（授業のない日：祝日・休校・土日）／'special'（振替・変則授業の日）／null（ふつうの日）
    //   note  … セルに出す短い説明（例：文化の日・休校・振替・変則授業）
    //   title … マウスを乗せたときに出す、詳しい説明（例：11/3（火）の時間割（文化の日の振替））
    /** @return array{date: Carbon, adjacent: bool, today: bool, state: string|null, note: string|null, title: string|null} */
    private function calendarCell(Carbon $date, Carbon $month, SchoolCalendar $calendar): array
    {
        $override = $calendar->dayOverride($date);    // 登録した休校・振替
        $holiday = $calendar->holidayName($date);      // 祝日の名前
        $specials = $calendar->specialClassesOn($date); // 変則授業

        [$state, $note] = match (true) {
            // 振替（ほかの日の時間割で授業）と、祝日にその日の時間割で授業をする日
            $override?->timetable_date !== null => ['special', $override->timetable_date->isSameDay($date) ? '授業日' : '振替'],
            // 変則授業（休校・祝日・土日でも、変則授業があれば授業がある日）
            $specials->isNotEmpty() => ['special', '変則授業'],
            $override !== null => ['closed', '休校'],
            // 祝日（「振替休日 (憲法記念日)」のような長い名前は、セルでは括弧の前まで）
            $holiday !== null => ['closed', (string) preg_replace('/\s*\(.*\)$/u', '', $holiday)],
            $date->isWeekend() => ['closed', null],
            default => [null, null],
        };

        // 詳しい説明：その日の説明（祝日・休校・振替）と、変則授業の授業名・時限
        $details = array_filter([
            $calendar->dayNote($date),
            ...$specials->map(fn (SpecialClass $special) => '変則授業：'.Subject::whereKey($special->subject_id)->value('name')
                .'（'.($special->period_start === $special->period_end ? "{$special->period_start}限" : "{$special->period_start}〜{$special->period_end}限").'）')
                ->values()->all(),
        ]);

        return [
            'date' => $date,
            'adjacent' => ! $date->isSameMonth($month), // 前後の月の日（薄く表示する）
            'today' => $date->isToday(),
            'state' => $state,
            'note' => $note,
            'title' => $details === [] ? null : implode(' ／ ', $details),
        ];
    }

    // 登録の画面（?date= で日付を入れておける）
    public function create(Request $request, SchoolCalendar $calendar): View
    {
        // 選べるのは、今年度とこれからの年度のクラス・授業（終わった年度のものは出さない）
        $yearIds = AcademicYear::query()->whereDate('end_date', '>=', today())->pluck('id');

        return view('admin.schedules.form', [
            'classes' => SchoolClass::with('academicYear')->whereIn('academic_year_id', $yearIds)->orderBy('name')->get(),
            'subjects' => Subject::with('academicYear')->whereIn('academic_year_id', $yearIds)->orderBy('name')->get(),
            'date' => is_string($request->query('date')) ? $request->query('date') : null, // URL をいじって配列が来たときは無視
            'weekData' => $this->weekData($calendar),
        ]);
    }

    // 休校・振替を登録する（同じ日付がすでにあれば上書き）
    //   日付は「個別に選ぶ」（date_mode=dates：dates[] に飛び飛びの日付を何日でも）か
    //   「期間で選ぶ」（date_mode=range：start_date〜end_date の毎日）
    //   day_of_week … 何曜日の時間割で授業をするか（空なら休校）。振替は1日だけ選んだときだけ
    //   week        … どの週の曜日か（その週の月曜日の日付。省略すると、登録する日と同じ週）
    //   例：11/7（土）に、11/3（火・祝日）の授業をする → dates=[11/7]、day_of_week=2、week=11/2
    public function storeDay(Request $request): RedirectResponse
    {
        // 個別の日付の、空の欄は無視する（「＋ 日付を追加」で増やして、何も入れなかった欄）
        if ($request->has('dates')) {
            $request->merge(['dates' => $request->collect('dates')->filter(fn ($value) => filled($value))->values()->all()]);
        }

        $data = $request->validate([
            'date_mode' => ['required', Rule::in(['dates', 'range'])],
            // 個別に選ぶ：日付を1つ以上（同じ日付を2回は入れない）
            'dates' => ['exclude_unless:date_mode,dates', 'required', 'array', 'max:'.self::MAX_DAYS],
            'dates.*' => ['exclude_unless:date_mode,dates', 'date_format:Y-m-d', 'distinct'],
            // 期間で選ぶ：開始日〜終了日の毎日（1日だけなら、開始日と終了日を同じ日に）
            'start_date' => ['exclude_unless:date_mode,range', 'required', 'date_format:Y-m-d'],
            'end_date' => ['exclude_unless:date_mode,range', 'required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'day_of_week' => ['nullable', 'integer', Rule::in(array_keys(Subject::DAYS))], // 空なら休校
            'week' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:100'],
        ], [
            'dates.required' => '日付を1つ以上選んでください。',
            'dates.max' => '日付は、一度に'.self::MAX_DAYS.'日までにしてください。',
            'dates.*.distinct' => ':attributeが、ほかの欄と同じ日付です。',
            'end_date.after_or_equal' => '終了日は、開始日と同じ日か、それより後にしてください。',
        ], [
            'date_mode' => '日付の選び方',
            'dates' => '日付',
            'dates.*' => ':position番目の日付',
            'start_date' => '開始日',
            'end_date' => '終了日',
            'day_of_week' => '時間割',
            'week' => '週',
            'note' => 'メモ',
        ]);

        $dates = $this->selectedDates($data);
        foreach ($dates as $date) {
            $this->ensureDateEditable($date); // 読み取り専用の年度の日付は変更させない
        }

        // 振替（ほかの日の時間割で授業）は1日だけ。2日以上をまとめて登録できるのは休校だけ
        if (isset($data['day_of_week']) && count($dates) > 1) {
            throw ValidationException::withMessages([
                'day_of_week' => '2日以上を選んだときは「授業なし（休校）」だけ登録できます。振替は1日ずつ登録してください。',
            ]);
        }
        $timetableDate = isset($data['day_of_week'])
            ? $this->timetableDateOrFail($dates[0], (int) $data['day_of_week'], $data['week'] ?? null)
            : null; // 休校

        $days = DB::transaction(fn () => array_map(function (Carbon $date) use ($timetableDate, $data) {
            // whereDate で探す（DB によって日付の保存のされ方が違っても、日付だけで比べられるように）
            $day = CalendarDay::whereDate('date', $date->toDateString())->first() ?? new CalendarDay(['date' => $date->toDateString()]);
            $day->fill([
                'timetable_date' => $timetableDate?->toDateString(),
                'note' => $data['note'] ?? null,
            ])->save();

            return $day;
        }, $dates));

        return redirect()->route('admin.schedules.index', ['date' => $dates[0]->toDateString()])
            ->with('status', self::datesLabel($dates, $data['date_mode'] === 'range')."を「{$days[0]->label}」にしました。");
    }

    // 選んだ日付（古い順。同じ日付は1つだけ）
    /**
     * @param  array<string, mixed>  $data
     * @return non-empty-list<Carbon>
     */
    private function selectedDates(array $data): array
    {
        if ($data['date_mode'] === 'range') {
            $start = Carbon::parse((string) $data['start_date']);
            $end = Carbon::parse((string) $data['end_date']);
            if ($start->diffInDays($end) + 1 > self::MAX_DAYS) {
                throw ValidationException::withMessages(['end_date' => '期間は、'.self::MAX_DAYS.'日までにしてください。']);
            }
            $dates = [$start->copy()];
            for ($date = $start->copy()->addDay(); $date->lte($end); $date->addDay()) {
                $dates[] = $date->copy();
            }

            return $dates;
        }

        $dates = array_values(collect(is_array($data['dates']) ? $data['dates'] : [])
            ->map(fn ($date) => Carbon::parse((string) $date))
            ->sortBy(fn (Carbon $date) => $date->toDateString())
            ->all());
        if ($dates === []) { // validate の required で止まるので、ふつうは起きない
            throw ValidationException::withMessages(['dates' => '日付を1つ以上選んでください。']);
        }

        return $dates;
    }

    // 登録した日付の、メッセージ用の書き方
    //   期間：「12月24日〜1月7日（15日間）」、個別：「11月20日・11月27日」（6日以上は「11月20日・11月27日・12月4日ほか3日」）
    /** @param  non-empty-list<Carbon>  $dates */
    private static function datesLabel(array $dates, bool $isRange): string
    {
        $md = fn (Carbon $date) => $date->format('n月j日');
        $count = count($dates);
        if ($count === 1) {
            return $md($dates[0]);
        }
        if ($isRange) {
            return $md($dates[0]).'〜'.$md($dates[$count - 1])."（{$count}日間）";
        }

        return $count <= 5
            ? implode('・', array_map($md, $dates))
            : implode('・', array_map($md, array_slice($dates, 0, 3))).'ほか'.($count - 3).'日';
    }

    // 振替で使う時間割の日付：選んだ週の月曜日 ＋ 曜日（例：11/2 の週の火曜日 → 11/3）
    // 登録する日と同じ年度の中の日付だけ（年度が違うと、授業もクラスも別のものになるため）
    private function timetableDateOrFail(Carbon $date, int $dayOfWeek, ?string $week): Carbon
    {
        $year = AcademicYear::containing($date);
        if ($year === null) {
            throw ValidationException::withMessages(['date' => '授業をする日は、年度の期間の中から選んでください。']);
        }

        $timetableDate = Carbon::parse($week ?? $date->toDateString())
            ->startOfWeek(Carbon::MONDAY)
            ->addDays($dayOfWeek - 1);

        if (! $timetableDate->between($year->start_date, $year->end_date)) {
            $label = $timetableDate->format('n月j日').'（'.Subject::DAYS[$dayOfWeek].'）';
            throw ValidationException::withMessages(['week' => "{$label}は{$year->label}の外です。{$year->label}の中の週を選んでください。"]);
        }

        return $timetableDate;
    }

    // 振替の「どの週か」の選択肢を作るための材料（選んだ日付の年度の週を、画面の JavaScript が並べる）
    //   years   … 年度の期間 [{ label: '2026年度', start: '2026-04-01', end: '2027-03-31' }, ...]
    //   offDays … 授業のない日 { '2026-11-03': '文化の日', '2026-11-20': '休校：文化祭' }（週の選択肢に添える）
    /** @return array{years: array<int, array{label: string, start: string, end: string}>, offDays: array<string, string>} */
    private function weekData(SchoolCalendar $calendar): array
    {
        $years = AcademicYear::query()->orderBy('start_date')->get();
        if ($years->isEmpty()) {
            return ['years' => [], 'offDays' => []];
        }
        $first = $years->min('start_date');
        $last = $years->max('end_date');

        // 祝日（ただし、登録で授業をすることにした祝日は除く）と、登録した休校の日
        $offDays = $calendar->holidaysBetween($first, $last);
        $registered = CalendarDay::whereDate('date', '>=', $first)->whereDate('date', '<=', $last)->get();
        foreach ($registered as $day) {
            $key = $day->date->toDateString();
            if ($day->timetable_date === null) {
                $offDays[$key] = $day->note ? "休校：{$day->note}" : '休校';
            } else {
                unset($offDays[$key]);
            }
        }

        return [
            'years' => $years->map(fn (AcademicYear $year) => [
                'label' => $year->label,
                'start' => $year->start_date->toDateString(),
                'end' => $year->end_date->toDateString(),
            ])->values()->all(),
            'offDays' => $offDays,
        ];
    }

    public function destroyDay(CalendarDay $calendarDay): RedirectResponse
    {
        $this->ensureDateEditable($calendarDay->date); // 読み取り専用の年度の日付は取り消せない

        $calendarDay->delete();

        return back()->with('status', "{$calendarDay->date->format('n月j日')}の設定を取り消しました。");
    }

    // 変則授業を登録する（同じ授業・同じ日付がすでにあれば上書き）
    public function storeSpecialClass(Request $request): RedirectResponse
    {
        $max = Subject::maxPeriod();
        $data = $request->validate([
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'period_start' => ['required', 'integer', "between:1,$max"],
            // 終了時限は開始時限以上（1限だけなら開始と同じ）
            'period_end' => ['required', 'integer', "between:1,$max", 'gte:period_start'],
            'note' => ['nullable', 'string', 'max:100'],
        ], [], [
            'subject_id' => '授業',
            'date' => '日付',
            'period_start' => '開始時限',
            'period_end' => '終了時限',
            'note' => 'メモ',
        ]);

        $this->ensureDateEditable($data['date']);

        // 変則授業の日付は、その授業の年度の中だけ（ほかの年度の日に授業を入れないように）
        $subject = Subject::with('academicYear')->findOrFail((int) $data['subject_id']); // int にしないと、配列のときは Collection が返る型になる
        if (! Carbon::parse($data['date'])->between($subject->academicYear->start_date, $subject->academicYear->end_date)) {
            throw ValidationException::withMessages([
                'date' => "日付は、この授業の年度（{$subject->academicYear->label}）の中から選んでください。",
            ]);
        }

        $special = SpecialClass::where('subject_id', $data['subject_id'])->whereDate('date', $data['date'])->first()
            ?? new SpecialClass(['subject_id' => $data['subject_id'], 'date' => $data['date']]);
        $special->fill($data)->save();

        return redirect()->route('admin.schedules.index', ['date' => $data['date']])
            ->with('status', "「{$special->subject->name}」の変則授業を{$special->date->format('n月j日')}に登録しました。");
    }

    public function destroySpecialClass(SpecialClass $specialClass): RedirectResponse
    {
        $this->ensureDateEditable($specialClass->date); // 読み取り専用の年度の日付は取り消せない

        $specialClass->delete();

        return back()->with('status', '変則授業を取り消しました。');
    }

    // あるクラスの、ある日の授業の一覧（授業変更の画面で「どの授業か」を選ぶために、画面の JavaScript から呼ぶ）
    public function lessons(Request $request): JsonResponse
    {
        $data = $request->validate([
            'school_class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json($this->lessonsFor((int) $data['school_class_id'], Carbon::parse($data['date'])));
    }

    // クラスの授業変更を登録する
    public function storeLessonChange(Request $request): RedirectResponse
    {
        $max = Subject::maxPeriod();
        $lessonFormat = 'regex:/^\d+:\d+:\d+$/'; // 「授業ID:開始時限:終了時限」

        $data = $request->validate([
            'school_class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'type' => ['required', Rule::in(array_keys(ClassLessonChange::TYPES))],
            'date' => ['required', 'date_format:Y-m-d'],
            'lesson' => ['exclude_if:type,add', 'required', $lessonFormat],
            // 元の授業のうち、変更する時限（2時限以上続く授業で一部だけ変えるとき。省略すると全部）
            'lesson_period_start' => ['exclude_if:type,add', 'nullable', 'integer', "between:1,$max"],
            'lesson_period_end' => ['exclude_if:type,add', 'nullable', 'integer', "between:1,$max", 'gte:lesson_period_start'],
            'to_subject_id' => ['exclude_unless:type,change,add', 'required', 'integer', 'exists:subjects,id'],
            'to_date' => ['exclude_unless:type,move,swap', 'required', 'date_format:Y-m-d'],
            'to_period_start' => ['exclude_unless:type,move,add', 'required', 'integer', "between:1,$max"],
            'to_period_end' => ['exclude_unless:type,move,add', 'required', 'integer', "between:1,$max", 'gte:to_period_start'],
            'to_lesson' => ['exclude_unless:type,swap', 'required', $lessonFormat],
            // 相手の授業のうち、入れ替える時限（2時限以上続く授業で一部だけ入れ替えるとき。省略すると全部）
            'to_lesson_period_start' => ['exclude_unless:type,swap', 'nullable', 'integer', "between:1,$max"],
            'to_lesson_period_end' => ['exclude_unless:type,swap', 'nullable', 'integer', "between:1,$max", 'gte:to_lesson_period_start'],
            'note' => ['nullable', 'string', 'max:100'],
        ], [], [
            'school_class_id' => 'クラス',
            'type' => '変更の種類',
            'date' => '日付',
            'lesson' => '授業',
            'lesson_period_start' => '変更する時限（開始）',
            'lesson_period_end' => '変更する時限（終了）',
            'to_subject_id' => '代わりにする授業',
            'to_date' => '移動先・入れ替える相手の日付',
            'to_period_start' => '開始時限',
            'to_period_end' => '終了時限',
            'to_lesson' => '入れ替える相手の授業',
            'to_lesson_period_start' => '入れ替える時限（開始）',
            'to_lesson_period_end' => '入れ替える時限（終了）',
            'note' => 'メモ',
        ]);

        $classId = (int) $data['school_class_id'];
        $type = (string) $data['type'];
        $date = Carbon::parse((string) $data['date']);

                $this->ensureDateEditable($date);
        if (isset($data['to_date'])) {
            $this->ensureDateEditable((string) $data['to_date']);
        }

        // クラスと授業は、その日の年度のものだけ（クラス・授業は年度ごとに別のものなので）
        $year = AcademicYear::containing($date);
        if ($year === null || (int) SchoolClass::whereKey($classId)->value('academic_year_id') !== $year->id) {
            throw ValidationException::withMessages(['school_class_id' => 'クラスは、その日付の年度のクラスを選んでください。']);
        }
        if (isset($data['to_date']) && AcademicYear::containing(Carbon::parse((string) $data['to_date']))?->id !== $year->id) {
            throw ValidationException::withMessages(['to_date' => "移動先・入れ替える相手の日付は、{$year->label}の中から選んでください。"]);
        }
        if (isset($data['to_subject_id']) && (int) Subject::whereKey($data['to_subject_id'])->value('academic_year_id') !== $year->id) {
            throw ValidationException::withMessages(['to_subject_id' => "代わりにする授業は、{$year->label}の授業を選んでください。"]);
        }

        $base = [
            'group_id' => (string) Str::uuid(),
            'type' => $type,
            'school_class_id' => $classId,
            'note' => $data['note'] ?? null,
        ];

        // 元の授業（このクラスが、その日・その時限に、本当にその授業を受けるか確かめる）
        // 時限が選ばれていれば、その時限だけを変更する（例：3〜5限の授業の4限だけ）
        [$subjectId, $start, $end] = $type === 'add'
            ? [null, (int) $data['to_period_start'], (int) $data['to_period_end']]
            : $this->lessonOrFail(
                $classId, $date, (string) $data['lesson'],
                self::intOrNull($data, 'lesson_period_start'), self::intOrNull($data, 'lesson_period_end'), 'lesson',
            );
        $slot = ['date' => $date->toDateString(), 'period_start' => $start, 'period_end' => $end];

        // 移動先の時限の数は、元の授業とそろえる（1時限の授業が3時限分に増えたりしないように）
        if ($type === 'move' && (int) $data['to_period_end'] - (int) $data['to_period_start'] !== $end - $start) {
            $count = $end - $start + 1;
            throw ValidationException::withMessages([
                'to_period_end' => "移動先の時限の数を、元の授業（{$count}時限）とそろえてください。",
            ]);
        }

        $rows = match ($type) {
            'change' => [$base + $slot + ['from_subject_id' => $subjectId, 'to_subject_id' => (int) $data['to_subject_id']]],
            'cancel' => [$base + $slot + ['from_subject_id' => $subjectId, 'to_subject_id' => null]],
            'add' => [$base + $slot + ['from_subject_id' => null, 'to_subject_id' => (int) $data['to_subject_id']]],
            'move' => [
                $base + $slot + ['from_subject_id' => $subjectId, 'to_subject_id' => null],
                $base + [
                    'date' => (string) $data['to_date'],
                    'period_start' => (int) $data['to_period_start'],
                    'period_end' => (int) $data['to_period_end'],
                    'from_subject_id' => null,
                    'to_subject_id' => $subjectId,
                ],
            ],
            'swap' => $this->swapRows(
                $base, $slot, (int) $subjectId, $start, $end, $classId, (string) $data['to_date'], (string) $data['to_lesson'],
                self::intOrNull($data, 'to_lesson_period_start'), self::intOrNull($data, 'to_lesson_period_end'),
            ),
            default => [],
        };

        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                ClassLessonChange::create($row);
            }
        });

        $created = ClassLessonChange::with(['schoolClass', 'fromSubject', 'toSubject'])->where('group_id', $base['group_id'])->orderBy('id')->get();

        return redirect()->route('admin.schedules.index', ['date' => $date->toDateString()])
            ->with('status', '授業変更を登録しました：'.ClassLessonChange::describeGroup($created));
    }

    // 授業変更を取り消す
    public function destroyLessonChange(string $group): RedirectResponse
    {
        $changes = ClassLessonChange::where('group_id', $group)->get();
        $changes->each(fn (ClassLessonChange $change) => $this->ensureDateEditable($change->date));
        $changes->each->delete();

        return back()->with('status', '授業変更を取り消しました。');
    }

    // 入れ替えの2行を作る（相手の授業も、このクラスがその日・その時限に受けるものか確かめる）
    // 入れ替える時限の数はそろえる（1時限の授業と3時限の授業なら、相手の3時限のうち1時限を選んでもらう）
    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $slot
     * @return list<array<string, mixed>>
     */
    private function swapRows(
        array $base, array $slot, int $subjectId, int $start, int $end,
        int $classId, string $toDate, string $toLesson, ?int $toFrom, ?int $toTo,
    ): array {
        [$otherId, $otherStart, $otherEnd] = $this->lessonOrFail($classId, Carbon::parse($toDate), $toLesson, $toFrom, $toTo, 'to_lesson');

        $count = $end - $start + 1;
        $otherCount = $otherEnd - $otherStart + 1;
        if ($count !== $otherCount) {
            throw ValidationException::withMessages([
                'to_lesson' => "入れ替える時限の数をそろえてください（元の授業：{$count}時限、相手：{$otherCount}時限）。"
                    .'2時限以上続く授業は「時限」で、入れ替える時限を選べます。',
            ]);
        }

        // 同じ授業の、重なっている時限どうしは入れ替えられない
        if ($otherId === $subjectId && $toDate === $slot['date'] && $otherStart <= $end && $start <= $otherEnd) {
            throw ValidationException::withMessages(['to_lesson' => '同じ授業どうしは入れ替えられません。']);
        }

        return [
            $base + $slot + ['from_subject_id' => $subjectId, 'to_subject_id' => $otherId],
            $base + ['date' => $toDate, 'period_start' => $otherStart, 'period_end' => $otherEnd, 'from_subject_id' => $otherId, 'to_subject_id' => $subjectId],
        ];
    }

    // 「授業ID:開始時限:終了時限」を読み取り、そのクラスがその日にその授業を受けるか確かめる
    // $from・$to … その授業のうち、使う時限（2時限以上続く授業で一部だけ使うとき。null なら全部）
    /** @return array{int, int, int} [授業ID, 開始時限, 終了時限] */
    private function lessonOrFail(int $classId, CarbonInterface $date, string $lesson, ?int $from, ?int $to, string $field): array
    {
        [$subjectId, $start, $end] = array_map('intval', explode(':', $lesson));
        if ($start > $end) { // 画面の一覧からは選べない値（開始＞終了）
            throw ValidationException::withMessages([$field => '授業の時限が正しくありません。画面の一覧から選び直してください。']);
        }

        // 時限が選ばれていれば、その授業の時限の中かどうかを確かめて、その時限だけにする
        if ($from !== null && $to !== null) {
            if ($from < $start || $to > $end || $from > $to) {
                $range = $start === $end ? "{$start}限" : "{$start}〜{$end}限";
                throw ValidationException::withMessages([$field => "時限は、選んだ授業の時限（{$range}）の中から選んでください。"]);
            }
            [$start, $end] = [$from, $to];
        }

        // その授業を受けるクラスは SubjectClassMap で求める（受講生と在籍のモデルは読み込まない）
        $subject = Subject::with('schedules')->find($subjectId);
        if ($subject !== null) {
            $this->classMap->apply(collect([$subject]));
        }
        foreach (range($start, max($start, $end)) as $period) {
            if ($subject === null || ! in_array($classId, $subject->classIdsOn($date, $period), true)) {
                throw ValidationException::withMessages([
                    $field => 'このクラスは、その日・その時限にこの授業がありません。画面の一覧から選び直してください。',
                ]);
            }
        }

        return [$subjectId, $start, $end];
    }

    // 入力の値を int で取り出す（空なら null）
    /** @param  array<string, mixed>  $data */
    private static function intOrNull(array $data, string $key): ?int
    {
        return isset($data[$key]) && is_numeric($data[$key]) ? (int) $data[$key] : null;
    }

    // あるクラスの、ある日の授業（続けて受ける時限は1つにまとめる。時限の順）
    /** @return list<array{value: string, label: string, subject_id: int, period_start: int, period_end: int}> */
    private function lessonsFor(int $classId, CarbonInterface $date): array
    {
        $changedIds = ClassLessonChange::whereDate('date', $date->toDateString())
            ->where('school_class_id', $classId)
            ->whereNotNull('to_subject_id')
            ->pluck('to_subject_id');
        // このクラスの生徒が受けている授業（その授業の年度の在籍で、このクラスの生徒。SQL 1本）と、授業変更で代わりにする授業
        //   授業を受けるクラスも SubjectClassMap で入れる（受講生と在籍のモデルは読み込まない）
        $takenIds = $this->classMap->subjectIdsTakenBy([$classId]);
        $subjects = $this->classMap->apply(Subject::with('schedules')
            ->where(fn ($q) => $q
                ->whereKey($takenIds)
                ->orWhereIn('id', $changedIds))
            ->get());

        $lessons = [];
        foreach ($subjects as $subject) {
            $periods = array_values(array_filter(
                $subject->periodsOn($date),
                fn (int $period) => in_array($classId, $subject->classIdsOn($date, $period), true),
            ));
            foreach (self::ranges($periods) as [$start, $end]) {
                $lessons[] = [
                    'value' => "{$subject->id}:{$start}:{$end}",
                    'label' => ($start === $end ? "{$start}限" : "{$start}〜{$end}限").' '.$subject->name,
                    'subject_id' => $subject->id,
                    'period_start' => $start,
                    'period_end' => $end,
                ];
            }
        }
        usort($lessons, fn (array $a, array $b) => $a['period_start'] <=> $b['period_start']);

        return $lessons;
    }

    // 時限の一覧を、続いている時限ごとにまとめる（例：[1, 2, 4] → [[1, 2], [4, 4]]）
    /**
     * @param  list<int>  $periods  時限（小さい順）
     * @return list<array{0: int, 1: int}>  [開始, 終了] の一覧
     */
    private static function ranges(array $periods): array
    {
        $ranges = [];
        foreach ($periods as $period) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1] === $period - 1) {
                $ranges[$last][1] = $period;
            } else {
                $ranges[] = [$period, $period];
            }
        }

        return $ranges;
    }
}