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
<div class="calendar-container">
    {{-- ◀ 今週 ▶（週の表示を押すとカレンダーが開く）。クラスの分析の「これまでの出席」でも同じものを使う --}}
    @include('partials.week-nav')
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