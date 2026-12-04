@extends('layouts.app')
@section('title', $subject->name.' の出席')
@push('styles')
<style>
    .list-table {
        overflow-x: auto;
        max-width: 100%;
    }
    .list-table table {
        border-collapse: separate;
        border-spacing: 0;
    }
    .list-table th {
        background-color: var(--color-main);
        color: var(--color-bg);
        border: 1px solid var(--color-bg);
        padding: 7px 20px;
    }
    .list-table td {
        color: var(--color-main);
        border: 1px solid var(--color-main);
        padding: 10px 20px;
    }

    .list-table th,
    .list-table td {
        white-space: nowrap;
        border-width: 0 1px 1px 0;
    }
    /* 先頭の列（名前・時限・授業名）は左に固定して、横にスクロールして前の月を見ても見えるようにする
        折り返してよいが、1〜2文字ずつにならないように、幅は 6em 以上 */
    .list-table tr > :first-child {
        position: sticky;
        left: 0;
        z-index: 1;
        white-space: normal;
        min-width: 6em;
        border-left-width: 1px;
    }
    .list-table td:first-child {
        background-color: var(--color-bg); /* 下を流れる列が透けないように */
    }
    .list-table thead th {
        border-top-width: 1px;
    }

    .list-table select {
        border: none;
        appearance: none;
        -webkit-appearance: none;
        -moz-appearance: none;
    }

    /* 変更したけれど、まだ反映していないセル */
    .list-table td.changed {
        background-color: var(--color-sub);
    }
    .list-table td.changed select {
        font-weight: bold;
    }

    /* 「1限と同じ出席にする」のあいだ、2つ目からの時限は1つ目の時限に合わせて変わる（直接は変えられない） */
    .list-table td.synced select {
        opacity: 0.5;
        pointer-events: none;
    }

    /* 表の上の「1限と同じ」「全員〜にする」 */
    .attendance-tools {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px 24px;
        margin-block: 10px;
    }

    /* 何も変えていないあいだは、反映ボタンを押せないことが分かるように薄くする */
    #attendance-apply:disabled {
        opacity: 0.4;
        cursor: default;
        background: var(--color-main);
    }
</style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $subject->name }}の出席</h1>
            {{-- 今日この授業があれば、受付中か次に受付が始まる時限の受付画面へ（受付画面で時限を切り替えられる） --}}
            @if ($hasLesson && $isToday)
                <div>
                    <a class="btn" href="{{ route('teacher.checkin.show', [$subject, 'period' => $checkinPeriod]) }}">出席を取る</a>
                </div>
            @endif
        </div>

        {{-- 日付の切り替え（前・次の授業は、この授業がある日へ。祝日・休校・振替・変則授業・授業変更も反映。年度の中になければ出さない） --}}
        <form class="button-group" method="GET" action="{{ route('teacher.subjects.attendance', $subject) }}">
            @if ($prevLessonDate)
                <a class="btn-action" href="{{ route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $prevLessonDate->toDateString()]) }}">« 前の授業</a>
            @endif
            <input type="date" name="date" value="{{ $date->toDateString() }}">
            <button class="btn">表示</button>
            @if ($nextLessonDate)
                <a class="btn-action" href="{{ route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $nextLessonDate->toDateString()]) }}">次の授業 »</a>
            @endif
            @unless ($isToday)
                <a class="btn-action" href="{{ route('teacher.subjects.attendance', $subject) }}">今日</a>
            @endunless
        </form>

        <p>
            <strong>{{ $date->format('Y年n月j日') }}（{{ $dayLabel }}）</strong>
            @unless ($hasLesson)
                <span>※ この日はこの授業の日ではありません（{{ $subject->schedule_label }}{{ $dayNote ? "／この日は{$dayNote}" : '' }}）。日付を確認してください。</span>
            @endunless
        </p>

        {{-- その日に授業がなければ、ここまで（名簿などは出さない） --}}
        @if ($hasLesson)
            {{-- 時限ごとの人数と、顔認証の受付時間 --}}
            <p>受講者 {{ $students->count() }}人</p>
            <ul>
                @foreach ($summaries as $period => ['counts' => $counts, 'window' => $window, 'taking' => $taking])
                    <li>
                        <strong>{{ $period }}限</strong>
                        出席 {{ $counts['present'] }}人 ／ 遅刻 {{ $counts['late'] }}人 ／ 公欠 {{ $counts['excused'] }}人 ／ 欠席 {{ $counts['absent'] }}人 ／ 未記録 {{ $counts['none'] }}人
                        @if ($taking !== $students->count())
                            <span class="muted">（この時限を受ける生徒 {{ $taking }}人）</span>
                        @endif
                        <br><span class="muted">顔認証の受付：{{ $window->label() }}</span>
                    </li>
                @endforeach
            </ul>

            <p class="muted">
                受付が終わっても顔認証をしなかった生徒は欠席になります。公欠と、受付時間の外の出欠は、下の表で変えて「反映」を押してください。
            </p>

            {{-- 変更したセルだけを送る（変えていないセルは送らないので、顔認証やほかの先生の記録を上書きしない。下の JavaScript） --}}
            <form method="POST" action="{{ route('teacher.subjects.attendance.update', $subject) }}" id="subject-attendance" data-first-period="{{ $periods[0] }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="date" value="{{ $date->toDateString() }}">

                @if ($lockReason === null && $students->isNotEmpty())
                    <div class="attendance-tools">
                        {{-- 2時限以上続く授業：2つ目からの時限を、1つ目の時限と同じにする --}}
                        @if (count($periods) > 1)
                            <label><input type="checkbox" id="same-as-first"> {{ $periods[0] }}限と同じ出席にする</label>
                        @endif
                        {{-- 記録がないセルだけを変える（顔認証などで記録があるセルはそのまま） --}}
                        <label>
                            記録がない生徒を全員、
                            <select id="bulk-status">
                                <option value="">選ぶ</option>
                                <option value="present">出席</option>
                                <option value="absent">欠席</option>
                            </select>
                            にする
                        </label>
                    </div>
                @endif

                <div class="list-table">
                    <table>
                        <tr>
                            <th>名前</th><th>学籍番号</th><th>クラス</th>
                            {{-- 列は、その日のこの授業の時限（3〜5限の授業なら 3限・4限・5限） --}}
                            @foreach ($periods as $period)
                                <th>{{ $period }}限</th>
                            @endforeach
                        </tr>
                        @forelse ($students as $student)
                            <tr data-student="{{ $student->id }}">
                                <td>{{ $student->name }}</td>
                                <td>{{ $student->student_number }}</td>
                                <td>{{ $student->enrollmentFor($year)?->schoolClass?->name ?? '未定' }}</td>
                                @foreach ($periods as $period)
                                    <td>
                                        @if ($takes[$student->id][$period])
                                            @php($attendance = $attendances->get("{$student->id}-{$period}"))
                                            {{-- 最初は記録のとおり（記録がなければ「未記録」。受付が終わったコマは「欠席（記録なし）」）
                                                 反映できなかったときは、変更した値に戻す（data-original は記録のままなので、色も付く） --}}
                                            {{-- status は AttendanceStatus（enum）なので、選択肢と比べるときは ->value（文字列）にする --}}
                                            @php($current = $attendance?->status?->value ?? 'none')
                                            @php($selected = old("statuses.{$student->id}.{$period}", $current))
                                            {{-- title … マウスを乗せると、記録方法（顔認証・手動とその先生）と時刻が出る --}}
                                            @php($recorded = $attendance ? $attendance->methodLabel().($attendance->method === \App\Enums\AttendanceMethod::Manual && $attendance->teacher ? "（{$attendance->teacher->name}）" : '').' '.$attendance->updated_at->format('n/j H:i') : null)
                                            <select name="statuses[{{ $student->id }}][{{ $period }}]"
                                                    data-original="{{ $current }}"
                                                    data-period="{{ $period }}"
                                                    aria-label="{{ $student->name }} {{ $period }}限"
                                                    @if ($recorded) title="{{ $recorded }}" @endif
                                                    @disabled($lockReason !== null)>
                                                <option value="none" @selected($selected === 'none')>{{ $summaries[$period]['absentIfMissing'] ? '欠席（記録なし）' : '未記録' }}</option>
                                                @foreach ($statusOptions as $value => $label)
                                                    <option value="{{ $value }}" @selected($selected === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <span>－</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ 3 + count($periods) }}">この授業の受講者はいません。</td></tr>
                        @endforelse
                    </table>
                </div>

                @if ($errors->any())
                    <ul class="error">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                @endif

                @if ($lockReason === null)
                    @if ($students->isNotEmpty())
                        <button class="btn" id="attendance-apply">反映</button>
                    @endif
                @else
                    <p>{{ $lockReason }}</p>
                @endif
            </form>

            @if (collect($takes)->flatten()->contains(false))
                <p class="muted">「－」は、クラスの授業変更で、その時限にこの授業を受けないクラスの生徒です。</p>
            @endif

            <p><a class="btn-action" href="{{ route('teacher.dashboard') }}">ホームへ戻る</a></p>
        @endif
    </div>
</main>
@endsection

@push('scripts')
    <script>
        // 出欠の変更：変えたセルに色を付け、「反映」では変えたセルだけを送る
        const attendanceForm = document.getElementById('subject-attendance');
        const applyButton = document.getElementById('attendance-apply');
        if (attendanceForm && applyButton) {
            const selects = [...attendanceForm.querySelectorAll('select[data-original]')];
            const rows = [...attendanceForm.querySelectorAll('tr[data-student]')];
            const changed = () => selects.filter((select) => select.value !== select.dataset.original);
            const sameAsFirst = document.getElementById('same-as-first');
            const firstPeriod = attendanceForm.dataset.firstPeriod;
            const bulkStatus = document.getElementById('bulk-status');
            let submitting = false;

            // 変えたセルに色を付けて、ボタンに件数を出す（何も変えていなければ押せない）
            const refresh = () => {
                selects.forEach((select) => select.closest('td').classList.toggle('changed', select.value !== select.dataset.original));
                const count = changed().length;
                applyButton.disabled = count === 0;
                applyButton.textContent = count > 0 ? `反映（${count}件）` : '反映';
            };

            // 「1限と同じ出席にする」：チェックしているあいだ、その行の2つ目からの時限を1つ目の時限と同じにする
            // （1つ目の時限を受けない生徒（「－」）は、そのまま）
            const followFirst = (row) => {
                const first = row.querySelector(`select[data-period="${firstPeriod}"]`);
                row.querySelectorAll('select[data-original]').forEach((select) => {
                    if (select === first) return;
                    const synced = Boolean(sameAsFirst?.checked && first);
                    select.closest('td').classList.toggle('synced', synced);
                    select.tabIndex = synced ? -1 : 0;
                    if (synced) select.value = first.value;
                });
            };

            attendanceForm.addEventListener('change', (event) => {
                if (event.target === sameAsFirst) {
                    rows.forEach(followFirst);
                } else if (event.target.dataset.period === firstPeriod) {
                    followFirst(event.target.closest('tr'));
                }
                refresh();
            });

            // 「記録がない生徒を全員、〜にする」：記録がないセルだけを変える（顔認証などで記録があるセルは、そのまま）
            bulkStatus?.addEventListener('change', () => {
                if (bulkStatus.value === '') return;
                selects.filter((select) => select.dataset.original === 'none').forEach((select) => { select.value = bulkStatus.value; });
                rows.forEach(followFirst);
                bulkStatus.value = '';
                refresh();
            });

            attendanceForm.addEventListener('submit', () => {
                // 変えていないセルは送らない（disabled の入力欄は送られない）
                selects.forEach((select) => { select.disabled = select.value === select.dataset.original; });
                submitting = true;
            });
            // 反映せずにほかの日・ほかの画面へ移ろうとしたら、確認する
            window.addEventListener('beforeunload', (event) => {
                if (!submitting && changed().length > 0) event.preventDefault();
            });
            // ブラウザの「戻る」でこの画面に戻ってきたときは、送る前の状態に戻す
            window.addEventListener('pageshow', () => {
                submitting = false;
                selects.forEach((select) => { select.disabled = false; });
                rows.forEach(followFirst);
                refresh();
            });
            rows.forEach(followFirst);
            refresh();
        }
    </script>
@endpush