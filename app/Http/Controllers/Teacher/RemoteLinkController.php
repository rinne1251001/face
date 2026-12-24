<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Controller;
use App\Http\Requests\DateQueryRequest;
use App\Http\Requests\Teacher\RemoteLinkRequest;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\RemoteLink;
use App\Models\Subject;
use App\Models\SubjectSchedule;
use App\Models\Teacher;
use App\Services\Checkin\CheckinTime;
use App\Services\SchoolCalendar;
use App\Services\SchoolPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

// 出席URL（授業の1コマに1本。生徒が自分の端末で出席を記録する。App\Models\RemoteLink）の一覧・発行・編集
//   出せるのは、自分が担当している授業の出席URLだけ（同じ授業の担当なら、ほかの先生が発行したものも出す・編集できる）
//   入力のチェックは RemoteLinkRequest。編集してよいかは、ルートの ->can('update', 'remoteLink')（RemoteLinkPolicy）
//   生徒が使う画面は RemoteCheckinController
class RemoteLinkController extends Controller
{
    use CurrentTeacher; // currentTeacher()（ログイン中の教師。ルートの auth:teacher で確かめ済み）

    private const PER_PAGE = 20;

    // 同じ端末の印に使う文字（1台目が A。27台目からは 27・28… の数字。sharedDevices()）
    private const DEVICE_LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    // 一覧：新しい日付・時限から。人数は、その出席URLで記録した出席の数。いま受付中かも出す（$now）
    public function index(Request $request, CheckinTime $time): View
    {
        $teacher = $this->currentTeacher($request);

        $links = RemoteLink::query()
            ->whereIn('subject_id', $teacher->subjects()->pluck('subjects.id'))
            ->with('subject')
            ->withCount('attendances')
            ->orderByDesc('date')
            ->orderByDesc('period')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('teacher.remote-links.index', ['links' => $links, 'now' => $time->now()]);
    }

    // 発行の画面（日付は今日。授業を選ぶと、その授業の次の日付にする）
    //   ?subject=授業ID・?date=2026-12-24・?period=時限 で、授業・日付・時限と受付時間（その時限の授業の時刻）を入れておける（教師のホームの「出席URL発行」）
    //     担当していない授業・学校にない時限は、入れない（空のまま）。?date= の形は DateQueryRequest で確かめる
    //     そのコマの出席URLをもう発行してあれば、その編集の画面を開く（1コマに1本なので、発行の画面では保存できない）
    public function create(DateQueryRequest $request, CheckinTime $time, SchoolPeriods $periods, SchoolCalendar $calendar): View|RedirectResponse
    {
        $teacher = $this->currentTeacher($request);
        $subject = $teacher->subjects()->whereKey($request->integer('subject'))->first();
        $date = $request->string('date')->toString() ?: $time->now()->toDateString();
        $period = $request->integer('period');
        $times = $periods->periods[$period] ?? null;

        if ($subject !== null && $times !== null) {
            $issued = RemoteLink::query()->where('subject_id', $subject->id)->where('date', $date)->where('period', $period)->first();
            if ($issued !== null) {
                return redirect()->route('teacher.remote-links.edit', $issued)->with('status', 'このコマの出席URLは、もう発行されています。');
            }
        }

        $subjects = $this->subjectChoices($teacher, $subject);
        $link = new RemoteLink([
            'subject_id' => $subject?->id,
            'date' => $date,
            ...($times === null ? [] : ['period' => $period, 'opens_at' => $times['start'], 'closes_at' => $times['end']]),
        ]);

        return view('teacher.remote-links.form', [
            'link' => $link,
            'subjects' => $subjects,
            'dayLabels' => self::dayLabels($subjects, $teacher),
            'nextDates' => self::nextDates($subjects, $teacher, $time->now()->startOfDay(), $calendar),
            'periods' => $periods->periods,
            'records' => null,
            'sharedDevices' => [],
        ]);
    }

    public function store(RemoteLinkRequest $request): RedirectResponse
    {
        $teacher = $this->currentTeacher($request);

        try {
            RemoteLink::query()->create($request->linkAttributes() + ['teacher_id' => $teacher->id]);
        } catch (UniqueConstraintViolationException) {
            // 同じコマの出席URLを、ほかの先生（または別のタブ）がほぼ同時に発行した
            return back()->withInput()->withErrors(['period' => 'このコマの出席URLは、もう発行されています。一覧から編集してください。']);
        }

        return redirect()->route('teacher.remote-links.index')->with('status', '出席URLを発行しました。');
    }

    // 編集の画面：URL（コピーできる）と、この出席URLで記録した出席（時刻・生徒・状態・端末・IP アドレス・ブラウザ）も出す
    //   端末・IP アドレス・ブラウザは照合ログに入っている（照合ログを消したあとの記録では出ない）
    //   端末 … 同じ端末から2人以上が記録していたら、端末ごとに A・B… の印を付ける（その記録には「要確認」も付いている）
    public function edit(Request $request, RemoteLink $remoteLink, SchoolPeriods $periods): View
    {
        $teacher = $this->currentTeacher($request);
        $subjects = $this->subjectChoices($teacher, $remoteLink->subject);
        $records = $remoteLink->attendances()
            ->with(['student', 'matchLog'])
            ->orderBy('checked_at')
            ->orderBy('id')
            ->get();

        return view('teacher.remote-links.form', [
            'link' => $remoteLink,
            'subjects' => $subjects,
            'dayLabels' => self::dayLabels($subjects, $teacher),
            'nextDates' => [], // 発行した日付を、授業を選び直しただけで変えない
            'periods' => $periods->periods,
            'records' => $records,
            'sharedDevices' => self::sharedDevices($records), // 出席の ID => 端末の印（A・B…）
        ]);
    }

    // 記録した出席があるときは、コマ（授業・日付・時限）を変えられない
    //   出席URLの行をロックしてから、記録があるかを確かめて、同じトランザクションで変える
    //     確かめてから変えるまでの間に、生徒の記録が入らないように（出席の行を入れるときは、外部キーの確認で、この行のロックを待つ）
    //   変えたあとで入る記録（変える前のコマとして受け付けていた分）は、記録する側が確かめる（RemoteCheckinController::detachIfMoved()）
    public function update(RemoteLinkRequest $request, RemoteLink $remoteLink): RedirectResponse
    {
        $attributes = $request->linkAttributes() + ['teacher_id' => $this->currentTeacher($request)->id];

        try {
            DB::transaction(static function () use ($remoteLink, $attributes): void {
                $link = RemoteLink::query()->whereKey($remoteLink->id)->lockForUpdate()->firstOrFail();
                if (! $link->isForLesson($attributes['subject_id'], $attributes['date'], $attributes['period']) && $link->attendances()->exists()) {
                    throw ValidationException::withMessages([
                        'period' => 'この出席URLで記録した出席があるため、授業・日付・時限は変えられません（受付時間とキーワードは変えられます）。',
                    ]);
                }
                $link->update($attributes);
            });
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['period' => 'このコマの出席URLは、もう発行されています。一覧から編集してください。']);
        }

        return redirect()->route('teacher.remote-links.index')->with('status', '出席URLを更新しました。');
    }

    /**
     * 同じ端末から2人以上が記録した出席に、端末ごとの印（A・B…）を付ける（ほかの出席には付けない）
     *
     * @param  Collection<int, Attendance>  $records
     * @return array<int, string> 出席の ID => 端末の印
     */
    private static function sharedDevices(Collection $records): array
    {
        $students = []; // 端末の目印 => [生徒ID => true]
        foreach ($records as $record) {
            $hash = $record->matchLog?->device_hash;
            if ($hash !== null) {
                $students[$hash][$record->student_id] = true;
            }
        }

        $labels = []; // 端末の目印 => 印（A〜Z。27台目からは 27・28…）
        foreach ($students as $hash => $ids) {
            if (count($ids) >= 2) {
                $n = count($labels);
                $labels[$hash] = $n < strlen(self::DEVICE_LETTERS) ? substr(self::DEVICE_LETTERS, $n, 1) : (string) ($n + 1);
            }
        }

        $marks = [];
        foreach ($records as $record) {
            $hash = $record->matchLog?->device_hash;
            if ($hash !== null && isset($labels[$hash])) {
                $marks[$record->id] = $labels[$hash];
            }
        }

        return $marks;
    }

    /**
     * 授業の選択肢：今年度に担当している授業（時間割の順）のうち、自分が担当する曜日があるもの（ownSchedules()）
     *   先に発行しておけるように、今日の授業だけでなく、担当する曜日の授業をすべて出す
     *   毎週の時間割がない授業（変則授業だけの授業）は、曜日の担当がないので、そのまま出す
     *   編集のとき・授業を決めて開いたときは、その授業（$current）も入れる（前の年度の授業でも、ほかの先生が担当する曜日だけの授業でも）
     *
     * @return Collection<int, Subject>
     */
    private function subjectChoices(Teacher $teacher, ?Subject $current = null): Collection
    {
        $year = AcademicYear::currentOrNewest();
        $subjects = $teacher->subjects()
            ->where('subjects.academic_year_id', $year?->id)
            ->with(['schedules.rooms', 'academicYear'])
            ->orderBySchedule()
            ->get()
            ->filter(static fn (Subject $subject): bool => $subject->schedules->isEmpty() || self::ownSchedules($subject, $teacher)->isNotEmpty())
            ->values();

        if ($current !== null && ! $subjects->contains('id', $current->id)) {
            $subjects->prepend($current->loadMissing('schedules.rooms'));
        }

        return $subjects;
    }

    /**
     * 授業名に添える曜日と時限：自分が担当する曜日の分だけ（例：火曜は自分、水曜はほかの先生の授業なら「火曜 1〜2限」）
     *   自分が担当する曜日がない授業（編集のときの、ほかの先生が担当する曜日だけの授業）は、すべての曜日を出す
     *
     * @param  Collection<int, Subject>  $subjects  subjectChoices()
     * @return array<int, string> 授業ID => 「月曜 1限・水曜 3〜5限」
     */
    private static function dayLabels(Collection $subjects, Teacher $teacher): array
    {
        $labels = [];
        foreach ($subjects as $subject) {
            $labels[$subject->id] = self::ownSchedules($subject, $teacher)->pluck('label')->implode('・') ?: $subject->schedule_label;
        }

        return $labels;
    }

    /**
     * 授業を選んだときに、日付の欄に入れる日：今日から先で、自分が担当する曜日の授業がある、いちばん近い日（今日あれば今日）
     *   授業の期間が終わっている授業は、祝日・休校を除いた、担当する曜日のいちばん近い日
     *   年度の終わりまでにない授業・毎週の時間割がない授業は入れない（日付はそのまま）
     *
     * @param  Collection<int, Subject>  $subjects  subjectChoices()
     * @return array<int, string> 授業ID => 'Y-m-d'
     */
    private static function nextDates(Collection $subjects, Teacher $teacher, CarbonImmutable $today, SchoolCalendar $calendar): array
    {
        $dates = [];
        foreach ($subjects as $subject) {
            $days = self::ownSchedules($subject, $teacher)->pluck('day_of_week');
            $end = $subject->academicYear?->end_date;
            if ($days->isEmpty() || $end === null) {
                continue;
            }
            $calendar->preload($today, $end); // 休校・振替をまとめて読む（2つ目の授業からは読まない）
            for ($date = $today; $date->lte($end); $date = $date->addDay()) {
                $source = $calendar->timetableDate($date);
                if ($source === null || ! $days->contains($source->dayOfWeekIso)) {
                    continue;
                }
                if ($subject->isInTerm($source)) {
                    $dates[$subject->id] = $date->toDateString();
                    break;
                }
                $dates[$subject->id] ??= $date->toDateString(); // 授業の期間の外。先に期間の中の日があれば、そちらにする
            }
        }

        return $dates;
    }

    /**
     * この先生が担当する曜日の時間割
     *   曜日ごとの「教室と担当教師」の行に、この先生がいる曜日。どの行にも担当教師を決めていない曜日は、授業の担当教師の全員が担当する
     *   （教室のカレンダーに出す先生 LessonPlaces::teachersIn() と同じ考え方）
     *
     * @return Collection<int, SubjectSchedule>
     */
    private static function ownSchedules(Subject $subject, Teacher $teacher): Collection
    {
        return $subject->schedules->filter(static function (SubjectSchedule $schedule) use ($teacher): bool {
            $teacherIds = $schedule->rooms->pluck('teacher_id')->filter();

            return $teacherIds->isEmpty() || $teacherIds->contains($teacher->id);
        })->values();
    }
}
