{{-- 週を移る部品（◀ 今週 ▶。週の表示を押すとカレンダーが開き、選んだ日の週に移る。CSS は app.css の .week-container）
     1週間のカレンダー（partials.week-calendar）と、クラスの分析の「これまでの出席」で使う
     $monday      … 表示している週の月曜日
     $isThisWeek  … 今週なら true
     $weekUrl     … 日付（Y-m-d）を受け取り、その週を表示するページの URL を返す関数
                    カレンダーで日を選んだときは、この URL の ?date= を選んだ日にして開く（ほかのクエリはそのまま）
     省略できるもの：
     $anchor      … 週を移ったあとに戻ってくる位置（ページの中の id）。省略すると、ページの上に戻る
     $hasPrevWeek・$hasNextWeek … false なら ◀・▶ を出さない（省略すると出す）
     $minDate・$maxDate … カレンダーで選べる日の範囲（Y-m-d。省略すると制限しない）
     $weekFormat  … 「○○の週」の日付の書き方（省略すると n月j日） --}}
@php
    $hash = isset($anchor) ? "#{$anchor}" : '';
    // 週の表示：今週・先週・来週は名前で、それ以外は「○○の週」
    //   今週かは、コントローラーが決めた $isThisWeek。先週・来週は、今週の月曜日から1週ずれているかで決める
    $thisMonday = $isThisWeek ? $monday : \Carbon\CarbonImmutable::instance(app(\Psr\Clock\ClockInterface::class)->now())->startOfWeek(\Carbon\CarbonInterface::MONDAY);
    $weekLabel = match (true) {
        $isThisWeek => '今週',
        $monday->isSameDay($thisMonday->copy()->subWeek()) => '先週',
        $monday->isSameDay($thisMonday->copy()->addWeek()) => '来週',
        default => $monday->format($weekFormat ?? 'n月j日').'の週',
    };
@endphp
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