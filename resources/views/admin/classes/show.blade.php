@extends('layouts.app')
@section('title', $schoolClass->name)
@push('styles')
<style>
    hr {
        color: var(--color-main);
        margin-block: 70px;
    }
    .table-container td {
        white-space: nowrap;
    }

    .calendar-container {
        width: 100%;
    }
    .week-container {
        display: flex;
        justify-content: space-around;
        align-items: center;
        padding-block: 10px;
    }
    .week-container > a {
        color: var(--color-main);
    }
    .week-container > a:hover {
        color: var(--color-accent);
    }
    .week-container > div {
        font-size: 1.4em;
        font-weight: bold;
        color: var(--color-main);
    }
    .calendar {
        overflow-x: auto;
        max-width: 100%;
    }
    .calendar table {
        display: inline-grid;
        /* 日の数は週によって5〜7日（土日は授業があるときだけ）なので、表の --days から受け取る */
        grid-template-columns: auto repeat(var(--days, 5), 1fr);
        border-top: 1px solid var(--color-main);
        border-left: 1px solid var(--color-main);
        width: 100%;
        min-width: 0;
    }
    .calendar thead,
    .calendar tbody,
    .calendar tr {
        display: contents;
    }
    .calendar th,
    .calendar td {
        padding: 10px;
        border-right: 1px solid var(--color-main);
        border-bottom: 1px solid var(--color-main);
        text-align: center;
        white-space: nowrap;
    }
    .calendar th {
        color: var(--color-bg);
        background-color: var(--color-main);
    }
    .calendar th:first-child {
        width: 3em;
    }
    .calendar td {
        font-size: 0.9em;
    }
    .calendar td div + div {
        margin-top: 5px;
    }
    /* 祝日・休校など、毎週の授業がない日 */
    .calendar .off {
        background-color: var(--color-sub);
    }
    .calendar th small {
        display: block;
        font-size: 0.75em;
        font-weight: normal;
    }
    /* 変則授業 */
    .calendar .special {
        color: var(--color-accent);
        font-weight: bold;
    }
    .schedule-list {
        width: clamp(100px, 100%, 600px);
        margin-top: 20px;
    }
    .schedule-list li {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 6px 0;
        border-bottom: 1px solid var(--color-sub);
    }
</style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $schoolClass->name }}</h1>
            <div>
                <a class="btn" href="{{ route('admin.classes.edit', $schoolClass) }}">編集</a>
            </div>
        </div>

        <div class="table-container">
            <table border="1">
                <tr>
                    <th>年度</th>
                    <td>{{ $academicYear->label }}</td>
                </tr>
                <tr>
                    <th>クラス名</th>
                    <td>{{ $schoolClass->name }}</td>
                </tr>
                <tr>
                    <th>学年</th>
                    <td>{{ $schoolClass->grade }}年</td>
                </tr>
                <tr>
                    <th>学科</th>
                    <td>{{ $departments->map(fn ($department) => "{$department['name']}（{$department['count']}人）")->join('、') ?: '－' }}</td>
                </tr>
                <tr>
                    <th>教室</th>
                    <td>{{ $classroom?->name ?? '未設定' }}</td>
                </tr>
                <tr>
                    <th>担任</th>
                    <td>{{ $teachers->pluck('name')->join('、') ?: '未設定' }}</td>
                </tr>
                <tr>
                    <th>人数</th>
                    <td>{{ $enrollments->count() }}人</td>
                </tr>
            </table>
        </div>

        <hr>

        <div class="table-container">
            <table>
                <thead>
                    <tr><th>出席番号</th><th>学籍番号</th><th>名前</th><th>学科</th><th>在籍年数</th></tr>
                </thead>
                <tbody>
                    @forelse ($enrollments as $enrollment)
                        <tr>
                            <td>{{ $enrollment->attend_number ?? '未定' }}</td>
                            <td>{{ $enrollment->student->student_number }}</td>
                            <td><a href="{{ route('admin.students.show', [$enrollment->student, 'year' => $academicYear->year]) }}">{{ $enrollment->student->name }}</a></td>
                            <td>{{ $enrollment->department->name }}</td>
                            <td>{{ $enrollment->student->years_count }}年</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">このクラスには、まだ生徒がいません。</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <hr>

        {{-- クラスとして受ける授業（祝日・休校・振替・変則授業・このクラスの授業変更を反映） --}}
        {{-- 週を移ったあとも、ページの上に戻らずにカレンダーの位置を表示する（#calendar） --}}
        <div class="calendar-container" id="calendar">
            <div class="week-container">
                @if ($hasPrevWeek)
                    <a href="{{ route('admin.classes.show', [$schoolClass, 'date' => $monday->copy()->subWeek()->toDateString()]) }}#calendar" aria-label="前の週">◀</a>
                @else
                    <span></span>
                @endif
                <div>{{ $isThisWeek ? '今週' : $monday->format('Y年n月j日').'の週' }}</div>
                @if ($hasNextWeek)
                    <a href="{{ route('admin.classes.show', [$schoolClass, 'date' => $monday->copy()->addWeek()->toDateString()]) }}#calendar" aria-label="次の週">▶</a>
                @else
                    <span></span>
                @endif
            </div>
            <div class="calendar">
                <table style="--days: {{ $days->count() }}">
                    <thead>
                        <tr>
                            <th></th>
                            @foreach ($days as $day)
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
                        @for ($period = 1; $period <= $lastPeriod; $period++)
                            <tr>
                                <th>{{ $period }}限</th>
                                @foreach ($days as $day)
                                    <td @class(['off' => $day['off']])>
                                        @foreach ($grid[$period][$day['date']->toDateString()] ?? [] as $item)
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
    </div>
</main>
@endsection