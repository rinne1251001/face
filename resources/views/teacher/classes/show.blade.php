@use('App\Enums\AttendanceStatus')
@extends('layouts.app')
@section('title', $schoolClass->name.' の出席状況')

@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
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

    /* 何も変えていないあいだは、反映ボタンを押せないことが分かるように薄くする */
    #class-attendance-apply:disabled {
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
                <h1>{{ $schoolClass->name }} の出席状況</h1>
            </div>

            {{-- 日付の切り替え --}}
            <form class="button-group" id="date-select-form" method="GET" action="{{ route('teacher.classes.show', $schoolClass) }}">
                <a class="btn-action" href="{{ route('teacher.classes.show', ['schoolClass' => $schoolClass, 'date' => $date->copy()->subDay()->toDateString()]) }}">« 前の日</a>
                <div class="input">
                    <input type="date" name="date" value="{{ $date->toDateString() }}">
                </div>
                <a class="btn-action" href="{{ route('teacher.classes.show', ['schoolClass' => $schoolClass, 'date' => $date->copy()->addDay()->toDateString()]) }}">次の日 »</a>
                @unless ($isToday) {{-- 今日かは、コントローラで1回だけ取った「今日」で決める --}}
                    <a class="btn-action" href="{{ route('teacher.classes.show', $schoolClass) }}">今日</a>
                @endunless
            </form>

            <p class="mt-4">
                <strong>{{ $date->format('Y年n月j日') }}（{{ $dayLabel }}）</strong>
                @if ($dayNote)<span class="warn">{{ $dayNote }}</span>@endif
            </p>

            @if ($students->isEmpty())
                <p class="muted">このクラスには生徒がいません。</p>
            @elseif ($subjects->isEmpty())
                <p class="mt-12">この日（{{ $dayLabel }}曜日）に、このクラスの生徒が受講する授業はありません。</p>
            @else
                {{-- あとから時間割を変えたときなど：いまの時間割にはないが、出欠の記録があるコマ --}}
                @if ($offTimetable !== [])
                    <p class="mt-12">※ {{ implode('・', $offTimetable) }}は、いまの時間割にはありませんが、出欠の記録があるため表示しています。</p>
                @endif

                {{-- 遅れて届いた打刻（回線が切れていて、端末にためておいたもの）。端末の時刻で判定しているので、先生が確かめる --}}
                @if ($reviewIds !== [])
                    <form class="review-note" method="POST" action="{{ route('teacher.classes.attendance.review', $schoolClass) }}">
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

                {{-- 変更したセルだけを送る（変えていないセルは送らないので、ほかの先生や受付の記録を上書きしない。下の JavaScript） --}}
                <form method="POST" action="{{ route('teacher.classes.attendance.update', $schoolClass) }}" id="class-attendance">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                    <div class="list-table">
                        <table>
                            <tr>
                                <th>名前</th>
                                {{-- 列は「授業 × 時限」（3〜5限の授業なら3列）。生徒ごとに選んで受ける授業は、時限ごとに「選択授業」の1列 --}}
                                @foreach ($columns as $column)
                                    <th>
                                        @if ($column['elective'])
                                            選択授業
                                        @else
                                            @php($subject = $column['subjects']->first())
                                            @if (in_array($subject->id, $mySubjectIds, true))
                                                <a href="{{ route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $date->toDateString()]) }}">{{ $subject->name }}</a>
                                            @else
                                                {{ $subject->name }}
                                            @endif
                                        @endif
                                        <br><span class="muted">{{ $column['period'] }}限</span>
                                    </th>
                                @endforeach
                            </tr>
                            @foreach ($students as $student)
                                <tr>
                                    <td><ruby>{{ $student->name }}<rt>{{ $student->furigana }}</rt></ruby></td>
                                    @foreach ($columns as ['subjects' => $columnSubjects, 'period' => $period, 'elective' => $elective])
                                        <td>
                                            {{-- この列で、この生徒が受けている授業（クラスの授業の列なら0か1つ。選択授業の列なら、その生徒が選んだ授業） --}}
                                            @forelse ($columnSubjects->filter(fn ($subject) => isset($cells["{$student->id}-{$subject->id}-{$period}"])) as $subject)
                                                @if ($elective)
                                                    <span class="elective-name">
                                                        @if (in_array($subject->id, $mySubjectIds, true))
                                                            <a href="{{ route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $date->toDateString()]) }}">{{ $subject->name }}</a>
                                                        @else
                                                            {{ $subject->name }}
                                                        @endif
                                                    </span>
                                                @endif
                                                {{-- 最初は記録のとおり（記録がなければ「未記録」。受付が終わったコマは「欠席（記録なし）」）
                                                     反映できなかったときは、変更した値に戻す（data-original は記録のままなので、色も付く） --}}
                                                {{-- status は AttendanceStatus（enum）なので、選択肢と比べるときは ->value（文字列）にする --}}
                                                @php($attendance = $attendances->get("{$student->id}-{$subject->id}-{$period}"))
                                                @php($current = AttendanceStatus::formValueOf($attendance?->status))
                                                @php($selected = old("statuses.{$student->id}.{$subject->id}.{$period}", $current))
                                                @php($shown["{$student->id}-{$subject->id}-{$period}"] = $current)
                                                <select name="statuses[{{ $student->id }}][{{ $subject->id }}][{{ $period }}]"
                                                        data-original="{{ $current }}"
                                                        aria-label="{{ $student->name }} {{ $subject->name }} {{ $period }}限"
                                                        @disabled($lockReason !== null)>
                                                    <option value="{{ AttendanceStatus::UNRECORDED }}" @selected($selected === AttendanceStatus::UNRECORDED)>{{ in_array("{$subject->id}-{$period}", $closedLessons, true) ? '欠席（記録なし）' : '未記録' }}</option>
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
                                            @empty
                                                <span>－</span>
                                            @endforelse
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </table>
                    </div>
                    {{-- 画面に出している、変える前の出欠（全セル分）。画面を開いたあとで記録が変わったセルを、気づかずに上書きしないため --}}
                    <input type="hidden" name="before" autocomplete="off" value="{{ json_encode($shown ?? []) }}">
                    @if ($errors->hasAny(['statuses', 'date', 'ids']))
                        <p class="warn">{{ $errors->first('statuses') ?: $errors->first('date') ?: $errors->first('ids') }}</p>
                    @endif
                    @if ($lockReason === null)
                        <button class="btn mt-4" id="class-attendance-apply">反映</button>
                    @else
                        <p class="muted">{{ $lockReason }}</p>
                    @endif
                </form>
                <p>「－」はその授業を受講していない生徒です。「選択授業」は、生徒ごとに選んで受ける授業です（どの授業かは、それぞれのセルの上に出ます）。「反映」を押すと、変更したところだけが記録されます（記録方法は「手動」）。</p>
            @endif
            @if ($away->isNotEmpty())
                <p class="muted">休学中・退学のため、表に出していない生徒：{{ $away->pluck('name')->join('、') }}（欠席には数えません）</p>
            @endif

        </div>
    </main>
@endsection

@push('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 担任による出欠の変更：変えたセルに色を付け、「反映」では変えたセルだけを送る
        const attendanceForm = document.getElementById('class-attendance');
        const applyButton = document.getElementById('class-attendance-apply');
        if (attendanceForm && applyButton) {
            const selects = [...attendanceForm.querySelectorAll('select[data-original]')];
            const changed = () => selects.filter((select) => select.value !== select.dataset.original);
            let submitting = false;

            // 変えたセルに色を付けて、ボタンに件数を出す（何も変えていなければ押せない）
            const refresh = () => {
                selects.forEach((select) => select.closest('td').classList.toggle('changed', select.value !== select.dataset.original));
                const count = changed().length;
                applyButton.disabled = count === 0;
                applyButton.textContent = count > 0 ? `反映（${count}件）` : '反映';
            };

            attendanceForm.addEventListener('change', refresh);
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
                refresh();
            });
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