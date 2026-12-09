{{-- 1週間の時間割のカレンダー（教師のホームの「担当授業」「担当クラス」）
     $week      … WeekTimetable::build() の戻り値（days … 表示する日、grid … [時限][日付] の授業、lastPeriod … 最後の時限）
     $monday    … 表示している週の月曜日
     $isThisWeek … 今週なら true
     $anchor    … 週を移ったあとに戻ってくる位置（ページの中の id）。ページの上に戻らないように --}}
<div class="calendar-container">
    <div class="week-container">
        <a href="{{ route('teacher.dashboard', ['date' => $monday->copy()->subWeek()->toDateString()]) }}#{{ $anchor }}" aria-label="前の週">◀</a>
        <div>{{ $isThisWeek ? '今週' : $monday->format('n月j日').'の週' }}<input type="date" style="display: none;"></div>
        <a href="{{ route('teacher.dashboard', ['date' => $monday->copy()->addWeek()->toDateString()]) }}#{{ $anchor }}" aria-label="次の週">▶</a>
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
                                    <div @class(['special' => $item['special']])>
                                        {{ $item['name'] }}@if ($item['special'])（変則）@endif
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
