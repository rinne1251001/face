@use('App\Enums\AttendanceStatus')
@extends('layouts.app')
@section('title', $subject->name.' の出席')
@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
    .hc-list caption { text-align: left; }
    .hc-list th > div,
    .hc-list th > div p {
        display: grid;
    }
    .hc-list th > div { gap: 7px; }
    .hc-list th > div > span:first-child { font-size: 1.2em; }
    .hc-list td div {
        display: flex;
        justify-content: space-between;
        gap: 10px;
    }

    .list-table th a { color: var(--color-bg); }
    /* 名前とフリガナ：ルビ（rt）を「名前の上の行」として並べる
       ふつうのルビは行の上にはみ出して表示されるので、td の padding の中に入ってしまう
       縦に並べると、ルビの高さもセルの中身に数えられるので、上下の空白（padding）がそろう */
    .list-table td ruby {
        display: inline-flex;
        flex-direction: column-reverse; /* HTML では「名前 → rt」の順なので、逆にして rt を上にする */
        align-items: center;            /* 名前とフリガナを中央でそろえる */
        vertical-align: top;            /* 文字の下にできる余白（ベースライン分）を作らない */
        line-height: 1.3;
    }
    .list-table td rt {
        font-size: 0.6em;
        line-height: 1.2;
    }

    .list-table select {
        border: none;
        appearance: none;
        -webkit-appearance: none;
        -moz-appearance: none; 
    }

    /* 選択授業の列：セルの上に、その生徒が受けている授業の名前を小さく出す */
    .list-table .elective-name {
        display: block;
        font-size: 0.8em;
        color: var(--color-font-light);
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

    /* 遅れて届いた打刻（回線が切れていて、あとから届いたもの）の印。マウスを乗せると、端末の時刻と届いた時刻が出る */
    .review-badge {
        display: inline-block;
        margin-left: 4px;
        padding: 0 6px;
        border-radius: 4px;
        font-size: 0.75em;
        font-weight: bold;
        color: var(--color-error-font, #c0392b);
        border: 1px solid currentColor;
        white-space: nowrap;
    }
    /* 入校証だけで記録した打刻の印（顔は確かめていない）。「要確認」ではないので、目立たない色にする */
    .card-badge {
        display: inline-block;
        margin-left: 4px;
        padding: 0 6px;
        border-radius: 4px;
        font-size: 0.75em;
        color: #555;
        border: 1px solid currentColor;
        white-space: nowrap;
    }
    /* 表の上の「要確認の打刻が n 件あります」 */
    .review-note {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px 16px;
        margin-block: 10px;
        padding: 10px 14px;
        border: 1px solid var(--color-error-font, #c0392b);
    }
</style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $subject->name }}の出席</h1>
            {{-- 今日この授業があれば、受付中か次に受付が始まる時限の受付画面へ（受付画面で時限を切り替えられる） --}}
            @if ($hasLesson && $isToday && $checkinPeriod !== null)
                <div>
                    <a class="btn" href="{{ route('teacher.checkin.show', [$subject, 'period' => $checkinPeriod]) }}">出席を取る</a>
                </div>
            @endif
        </div>

        {{-- 日付の切り替え（前・次の授業は、この授業がある日へ。祝日・休校・振替・変則授業・授業変更も反映。年度の中になければ出さない） --}}
        <form class="button-group" id="date-select-form" method="GET" action="{{ route('teacher.subjects.attendance', $subject) }}">
            @if ($prevLessonDate)
                <a class="btn-action" href="{{ route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $prevLessonDate->toDateString()]) }}">« 前の授業</a>
            @endif
            <div class="input">
                <input type="date" name="date" value="{{ $date->toDateString() }}">
            </div>
            @if ($nextLessonDate)
                <a class="btn-action" href="{{ route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $nextLessonDate->toDateString()]) }}">次の授業 »</a>
            @endif
            @unless ($isToday)
                <a class="btn-action" href="{{ route('teacher.subjects.attendance', $subject) }}">今日</a>
            @endunless
        </form>

        
        @unless ($hasLesson)
            <p class="mt-12">※ この日はこの授業の日ではありません（{{ $subject->schedule_label }}{{ $dayNote ? "／この日は{$dayNote}" : '' }}）。日付を確認してください。</p>
        @endunless

        {{-- その日に授業がなければ、ここまで（名簿などは出さない） --}}
        @if ($hasLesson)
            {{-- あとから時間割を変えたときなど：いまの時間割にはないが、出欠の記録がある時限 --}}
            @if ($offTimetable !== [])
                <p class="mt-12">※ {{ implode('・', $offTimetable) }}限は、いまの時間割（{{ $subject->schedule_label }}{{ $dayNote ? "／この日は{$dayNote}" : '' }}）にはありませんが、出欠の記録があるため表示しています。</p>
            @endif
            <div class="table-container hc-list mt-4">
                {{-- 時限ごとの人数と、顔認証の受付時間 --}}
                <table>
                    <caption>
                        <p>受講者 {{ $students->count() }}人</p>
                    </caption>
                    @foreach ($summaries as $period => ['counts' => $counts, 'window' => $window, 'taking' => $taking])
                        <tr>
                            <th rowspan="5">
                                <div>
                                    <span>{{ $period }}限</span>
                                    {{-- 時刻は、その時限の受付時間（CheckinWindow。config/school.php の時限の時刻と opens_before から決まる） --}}
                                    @if ($taking !== $students->count())
                                        <span>（この時限を受ける生徒 {{ $taking }}人）</span>
                                    @endif
                                </div>
                            </th>
                            <td><div><span>出席 <span class="note">{{ $window->presentLabel() }}</span></span><span>{{ $counts['present'] }}人</span></div></td>
                        </tr>
                        <tr>
                            <td><div><span>遅刻 <span class="note">{{ $window->lateLabel() }}</span></span><span>{{ $counts['late'] }}人</span></div></td>
                        </tr>
                        <tr>
                            <td><div><span>公欠</span><span>{{ $counts['excused'] }}人</span></div></td>
                        </tr>
                        <tr>
                            <td><div><span>欠席</span><span>{{ $counts['absent'] }}人</span></div></td>
                        </tr>
                        <tr>
                            <td><div><span>未記録</span><span>{{ $counts[AttendanceStatus::UNRECORDED] }}人</span></div></td>
                        </tr>
                    @endforeach
                </table>
            </div>

            <p class="note">
                受付が終わっても顔認証をしなかった生徒は欠席になります。公欠と、受付時間の外の出欠は、下の表で変えて「反映」を押してください。
            </p>

            {{-- 遅れて届いた打刻（回線が切れていて、端末にためておいたもの）。端末の時刻で判定しているので、先生が確かめる
                 出欠が合っていれば「確認済みにする」、違っていれば下の表で変えて「反映」（そのときも印は外れる） --}}
            @if ($reviewIds !== [])
                <form class="review-note" method="POST" action="{{ route('teacher.subjects.attendance.review', $subject) }}">
                    @csrf
                    <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                    {{-- 画面に「要確認」と出している記録だけを、確認済みにする（このあとで届いた打刻は、残る） --}}
                    @foreach ($reviewIds as $reviewId)
                        <input type="hidden" name="ids[]" value="{{ $reviewId }}">
                    @endforeach
                    <span>
                        <strong>要確認の打刻が {{ count($reviewIds) }} 件あります。</strong>
                        あとから届いた打刻、手動の記録と食い違う打刻、出席URLで同じ端末から何人も記録した打刻です（表の「要確認」に、マウスを乗せると理由が出ます）。
                        出欠が違っていれば、下の表で変えて「反映」してください。
                    </span>
                    @if ($lockReason === null)
                        <button class="btn">{{ count($reviewIds) }}件を確認済みにする</button>
                    @endif
                </form>
            @endif

            {{-- 変更したセルだけを送る（変えていないセルは送らないので、顔認証やほかの先生の記録を上書きしない。下の JavaScript） --}}
            <form class="mt-8" method="POST" action="{{ route('teacher.subjects.attendance.update', $subject) }}" id="subject-attendance" data-first-period="{{ $periods[0] }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="date" value="{{ $date->toDateString() }}">

                @if ($lockReason === null && $students->isNotEmpty())
                    <div class="attendance-tools">
                        {{-- 2時限以上続く授業：2つ目からの時限を、1つ目の時限と同じにする --}}
                        @if (count($periods) > 1)                                
                                <label class="checkbox">
                                    <input type="checkbox" id="same-as-first"> 
                                    <svg><use href="#check" /></svg>
                                    {{ $periods[0] }}限と同じ出席にする
                                </label>
                        @endif
                        {{-- 記録がないセルだけを変える（顔認証などで記録があるセルはそのまま） --}}
                        <label>
                            記録がない生徒を全員、
                            <select class="selectbox" id="bulk-status">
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
                                <td><ruby>{{ $student->name }}<rt>{{ $student->furigana }}</rt></ruby></td>
                                <td>{{ $student->student_number }}</td>
                                <td>{{ $student->enrollmentFor($year)?->schoolClass?->name ?? '未定' }}</td>
                                @foreach ($periods as $period)
                                    <td>
                                        @if ($takes[$student->id][$period])
                                            @php($attendance = $attendances->get("{$student->id}-{$period}"))
                                            {{-- 最初は記録のとおり（記録がなければ「未記録」。受付が終わったコマは「欠席（記録なし）」）
                                                 反映できなかったときは、変更した値に戻す（data-original は記録のままなので、色も付く） --}}
                                            {{-- status は AttendanceStatus（enum）なので、選択肢と比べるときは ->value（文字列）にする --}}
                                            @php($current = AttendanceStatus::formValueOf($attendance?->status))
                                            @php($selected = old("statuses.{$student->id}.{$period}", $current))
                                            @php($shown["{$student->id}-{$period}"] = $current)
                                            {{-- title … マウスを乗せると、記録方法（顔認証・手動とその先生）と時刻が出る --}}
                                            @php($recorded = $attendance ? $attendance->methodLabel().($attendance->method === \App\Enums\AttendanceMethod::Manual && $attendance->teacher ? "（{$attendance->teacher->name}）" : '').' '.$attendance->updated_at->format('n/j H:i') : null)
                                            <select name="statuses[{{ $student->id }}][{{ $period }}]"
                                                    data-original="{{ $current }}"
                                                    data-period="{{ $period }}"
                                                    aria-label="{{ $student->name }} {{ $period }}限"
                                                    @if ($recorded) title="{{ $recorded }}" @endif
                                                    @disabled($lockReason !== null)>
                                                <option value="{{ AttendanceStatus::UNRECORDED }}" @selected($selected === AttendanceStatus::UNRECORDED)>{{ $summaries[$period]['absentIfMissing'] ? '欠席（記録なし）' : '未記録' }}</option>
                                                @foreach ($statusOptions as $value => $label)
                                                    <option value="{{ $value }}" @selected($selected === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            @if ($attendance?->method === \App\Enums\AttendanceMethod::Card)
                                                @include('teacher.partials.card-badge')
                                            @endif
                                            @if ($attendance?->needs_review)
                                                @include('teacher.partials.review-badge', ['attendance' => $attendance])
                                            @endif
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

                {{-- 画面に出している、変える前の出欠（全セル分）。画面を開いたあとで記録が変わったセルを、気づかずに上書きしないため --}}
                <input type="hidden" name="before" autocomplete="off" value="{{ json_encode($shown ?? []) }}">

                @if ($errors->any())
                    <ul class="error">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                @endif

                @if ($lockReason === null)
                    @if ($students->isNotEmpty())
                        <button class="btn mt-4" id="attendance-apply">反映</button>
                    @endif
                @else
                    <p>{{ $lockReason }}</p>
                @endif
            </form>

            @if (collect($takes)->flatten()->contains(false))
                <p class="muted">「－」は、クラスの授業変更で、その時限にこの授業を受けないクラスの生徒です。</p>
            @endif
            @if ($away->isNotEmpty())
                <p class="muted">休学中・退学のため、表に出していない生徒：{{ $away->pluck('name')->join('、') }}（欠席には数えません）</p>
            @endif
        @endif
    </div>
</main>
@endsection

@push('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 出欠の変更：変えたセルに色を付け、「反映」では変えたセルだけを送る
        const UNRECORDED = @json(AttendanceStatus::UNRECORDED); // 未記録の選択肢の値（記録がないセル）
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
                selects.filter((select) => select.dataset.original === UNRECORDED).forEach((select) => { select.value = bulkStatus.value; });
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
        // カレンダーで日付を選んだら即座に画面を切り替える
        const dateForm = document.getElementById('date-select-form');
        const dateInput = dateForm?.querySelector('input[name="date"]');
        if (dateForm && dateInput) {
            dateInput.addEventListener('change', () => {
                if (dateInput.value) dateForm.submit();
            });
        }
    </script>
@endpush