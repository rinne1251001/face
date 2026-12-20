{{-- 1週間の時間割のカレンダー（教師のホーム、管理者のスケジュール・クラス・生徒・教師・教室・カメラの詳細、教師の分析で使う。CSS は app.css の「カレンダー」）
     $week        … WeekTimetable::build() の戻り値（days … 表示する日、grid … [時限][日付] の授業、lastPeriod … 最後の時限）
                    授業ごとの detail … 授業名の下に小さく出す一言（教室名・その日の担当の先生。null なら出さない。App\Services\LessonPlaces）
     $monday      … 表示している週の月曜日
     $isThisWeek  … 今週なら true
     $weekUrl     … 日付（Y-m-d）を受け取り、その週を表示するページの URL を返す関数
     $subjectUrl  … 授業の ID を受け取り、授業の詳細の URL を返す関数（null を返した授業は、リンクにせず名前だけ出す）
     省略できるもの：
     $anchor      … 週を移ったあとに戻ってくる位置（ページの中の id）。省略すると、ページの上に戻る
     $hasPrevWeek・$hasNextWeek … false なら ◀・▶ を出さない（省略すると出す）
     $minDate・$maxDate … カレンダーで選べる日の範囲（Y-m-d。省略すると制限しない）
     $weekFormat  … 「○○の週」の日付の書き方（省略すると n月j日） --}}
@php
    $hash = isset($anchor) ? "#{$anchor}" : '';
    // 週の表示：今週・先週・来週は名前で、それ以外は「○○の週」
    //   今週かは、コントローラーが決めた $isThisWeek。先週・来週は、今週の月曜日から1週ずれているかで決める
    $thisMonday = $isThisWeek ? $monday : today()->startOfWeek(\Carbon\CarbonInterface::MONDAY);
    $weekLabel = match (true) {
        $isThisWeek => '今週',
        $monday->isSameDay($thisMonday->copy()->subWeek()) => '先週',
        $monday->isSameDay($thisMonday->copy()->addWeek()) => '来週',
        default => $monday->format($weekFormat ?? 'n月j日').'の週',
    };
@endphp
<div class="calendar-container">
    <div class="week-container">
        @if ($hasPrevWeek ?? true)
            <a href="{{ $weekUrl($monday->copy()->subWeek()->toDateString()) }}{{ $hash }}" aria-label="前の週">◀</a>
        @else
            <span></span>
        @endif
        {{-- 週の表示を押すとカレンダーが開き、選んだ日の週に移る（コントローラーがその週の月曜日に直す） --}}
        <div class="week-picker">
            <button type="button" class="week-picker-button" aria-label="週を選ぶ（カレンダーが開きます）">
                {{ $weekLabel }}<span aria-hidden="true"></span>
            </button>
            {{-- 見えないが、ボタンに重ねておく（display: none にすると、カレンダーを開かないブラウザがある）
                 カレンダーは、今表示している週の月曜日から開く --}}
            <input type="date" class="week-picker-input" value="{{ $monday->toDateString() }}"
                   @isset($minDate) min="{{ $minDate }}" @endisset
                   @isset($maxDate) max="{{ $maxDate }}" @endisset
                   tabindex="-1" aria-hidden="true"
                   data-url="{{ $weekUrl($monday->toDateString()) }}" data-anchor="{{ $anchor ?? '' }}">
        </div>
        @if ($hasNextWeek ?? true)
            <a href="{{ $weekUrl($monday->copy()->addWeek()->toDateString()) }}{{ $hash }}" aria-label="次の週">▶</a>
        @else
            <span></span>
        @endif
    </div>
    <div class="calendar">
        <table style="--days: {{ $week['days']->count() }}">
            <thead>
                <tr>
                    <th></th>
                    @foreach ($week['days'] as $day)
                        <th>
                            {{ $day['label'] }} ({{ $day['date']->format('n/j') }})
                            @if ($day['note'])
                                <small>{{ $day['note'] }}</small>
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @for ($period = 1; $period <= $week['lastPeriod']; $period++)
                    <tr>
                        <th>{{ $period }}限</th>
                        @foreach ($week['days'] as $day)
                            <td @class(['off' => $day['off']])>
                                @foreach ($week['grid'][$period][$day['date']->toDateString()] ?? [] as $item)
                                    @php
                                        $url = $subjectUrl($item['id']); // null なら名前だけ出す
                                    @endphp
                                    <div @class(['special' => $item['special']])>
                                        {{-- 授業名と、その下に detail（教室名・担当の先生。管理者のスケジュールの表では出さない） --}}
                                        @if ($url !== null)
                                            <a href="{{ $url }}" style="display: grid; gap: 2px;">
                                                <span>{{ $item['name'] }}@if ($item['special'])（変則）@endif</span>
                                                @if (($item['detail'] ?? null) !== null)
                                                    <span style="font-size: 0.8em;">{{ $item['detail'] }}</span>
                                                @endif
                                            </a>
                                        @else
                                            <span style="display: grid; gap: 2px;">
                                                <span>{{ $item['name'] }}@if ($item['special'])（変則）@endif</span>
                                                @if (($item['detail'] ?? null) !== null)
                                                    <span style="font-size: 0.8em;">{{ $item['detail'] }}</span>
                                                @endif
                                            </span>
                                        @endif
                                    </div>
                                @endforeach
                            </td>
                        @endforeach
                    </tr>
                @endfor
            </tbody>
        </table>
    </div>
</div>

{{-- 1つのページで何回読み込まれても、JS は1回だけ出す --}}
@pushOnce('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 週の表示を押したら、カレンダーを開く
        document.addEventListener('click', (event) => {
            const button = event.target.closest('.week-picker-button');
            if (!button) return;
            const input = button.parentElement.querySelector('.week-picker-input');
            try {
                input.showPicker();
            } catch {
                // showPicker() がない・使えない古いブラウザ
                input.focus();
                input.click();
            }
        });

        // 日を選んだら、その日の週に移る（$anchor があれば、同じカレンダーの位置に戻る）
        document.addEventListener('change', (event) => {
            const input = event.target.closest('.week-picker-input');
            if (!input || !input.value) return;
            const url = new URL(input.dataset.url);
            url.searchParams.set('date', input.value);
            url.hash = input.dataset.anchor;
            location.href = url.toString();
        });
    </script>
@endPushOnce