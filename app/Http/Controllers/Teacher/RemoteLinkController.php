<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Concerns\CurrentTeacher;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\RemoteLinkRequest;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\RemoteLink;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\CheckinTime;
use App\Services\SchoolPeriods;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    // 発行の画面（日付は今日。?subject=授業ID で授業を選んでおける）
    public function create(Request $request, CheckinTime $time, SchoolPeriods $periods): View
    {
        $teacher = $this->currentTeacher($request);
        $subjects = $this->subjectChoices($teacher);
        $subjectId = $request->integer('subject');

        $link = new RemoteLink([
            'subject_id' => $subjects->contains('id', $subjectId) ? $subjectId : null,
            'date' => $time->now()->toDateString(),
        ]);

        return view('teacher.remote-links.form', [
            'link' => $link,
            'subjects' => $subjects,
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
        $records = $remoteLink->attendances()
            ->with(['student', 'matchLog'])
            ->orderBy('checked_at')
            ->orderBy('id')
            ->get();

        return view('teacher.remote-links.form', [
            'link' => $remoteLink,
            'subjects' => $this->subjectChoices($teacher, $remoteLink->subject),
            'periods' => $periods->periods,
            'records' => $records,
            'sharedDevices' => self::sharedDevices($records), // 出席の ID => 端末の印（A・B…）
        ]);
    }

    public function update(RemoteLinkRequest $request, RemoteLink $remoteLink): RedirectResponse
    {
        $teacher = $this->currentTeacher($request);

        try {
            $remoteLink->update($request->linkAttributes() + ['teacher_id' => $teacher->id]);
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
     * 授業の選択肢：今年度に担当している授業（時間割の順）。編集のときは、その出席URLの授業も入れる（前の年度の授業でも）
     *
     * @return Collection<int, Subject>
     */
    private function subjectChoices(Teacher $teacher, ?Subject $current = null): Collection
    {
        $year = AcademicYear::currentOrNewest();
        $subjects = $teacher->subjects()
            ->where('subjects.academic_year_id', $year?->id)
            ->with('schedules')
            ->orderBySchedule()
            ->get();

        if ($current !== null && ! $subjects->contains('id', $current->id)) {
            $subjects->prepend($current);
        }

        return $subjects;
    }
}
