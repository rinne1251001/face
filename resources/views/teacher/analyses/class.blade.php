
@extends('layouts.app')
@section('title', $class->name . 'の分析詳細')
@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
    /* 出席（これまでの出席）：授業の詳細の「これまでの出席」と同じ見た目。日が多いときは横にスクロールし、名前の列は残す */
    .history-table {
        overflow-x: auto;
    }

    .history-table th a {
        color: var(--color-bg);
    }

    .history-table th,
    .history-table td {
        white-space: nowrap;
        text-align: center;
    }

    /* 名前の列 */
    .history-table tbody td:first-child {
        text-align: left;
    }

    /* 2行目の見出し */
    .history-table thead tr + tr > :first-child {
        position: static;
        border-left-width: 0;
        min-width: 0;
        white-space: nowrap;
    }

    /* 時限の下の授業名 */
    .history-table .subject-name {
        display: block;
        font-size: .75em;
        font-weight: normal;
    }

    .history-table .absent {
        background-color: color-mix(in srgb, var(--color-accent), var(--color-bg) 20%);
        color: var(--color-bg);
        font-weight: bold;
    }

    .history-table .off,
    .history-table .unrecorded {
        color: var(--color-font-light);
    }
</style>
@endpush

@section('content')

    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>{{ $class->name }}の分析詳細</h1>
            </div>

            {{-- クラスの基本情報 --}}
            <div class="table-container">
                <table>
                    <tr>
                        <th>学科</th>
                        <td>
                            {{ $departments->map(fn ($department) => $departments->count() > 1 ? "{$department->name}（{$department->enrollments_count}人）" : $department->name)->join('・') ?: '－' }}
                        </td>
                    </tr>
                    <tr>
                        <th>担任</th>
                        <td>{{ $teachers->pluck('name')->join('・') ?: '未定' }}</td>
                    </tr>
                    <tr>
                        <th>出席率</th>
                        <td>{{ $overall === null ? '—' : $overall.'%' }}</td>
                    </tr>
                </table>
            </div>

            <div class="tabs mt-8">

                {{-- タブ --}}
                <div class="tab-scroll">
                    <div class="tab-list" style="--tab-count: 5;">
                        <label class="tab-label">
                            <input type="radio" name="tab" @checked($tab === 'calendar')>
                            カレンダー
                        </label>
                        <label class="tab-label">
                            <input type="radio" name="tab">
                            推移
                        </label>
                        <label class="tab-label">
                            <input type="radio" name="tab">
                            月別出席率一覧
                        </label>
                        <label class="tab-label">
                            <input type="radio" name="tab" @checked($tab === 'history')>
                            これまでの出席
                        </label>
                        <label class="tab-label">
                            <input type="radio" name="tab">
                            時限ごとの出席率
                        </label>
                        <span class="tab-indicator" aria-hidden="true"></span>
                    </div>
                </div>

                {{-- カレンダー --}}
                <div class="tab-panel" id="calendar">
                    @include('partials.week-calendar', [
                        'anchor' => 'calendar',
                        'weekUrl' => fn (string $date): string => route('teacher.analyses.class', [$class, 'date' => $date]),
                        'subjectUrl' => fn (int $id): ?string => in_array($id, $mySubjectIds, true) ? route('teacher.subjects.show', $id) : null,
                    ])
                </div>

                {{-- 推移 --}}
                <div class="tab-panel">

                    <div style="
                        display: grid;
                        row-gap: 40px;
                        grid-template-columns: repeat(auto-fit, minmax(min(400px, 100%), 1fr));
                    ">

                        {{-- 出席率：青紫 --}}
                        @include('teacher.analyses.partials.monthly-chart', [
                            'points' => $trend['present'],
                            'rateLabel' => '出席率',
                            'rateColor' => '#667DB5'
                        ])

                        {{-- 公欠率：グリーン --}}
                        @include('teacher.analyses.partials.monthly-chart', [
                            'points' => $trend['excused'],
                            'rateLabel' => '公欠率',
                            'rateColor' => '#78A994'
                        ])

                        {{-- 遅刻率：イエロー --}}
                        @include('teacher.analyses.partials.monthly-chart', [
                            'points' => $trend['late'],
                            'rateLabel' => '遅刻率',
                            'rateColor' => '#E3B65C'
                        ])

                        {{-- 欠席率：コーラル --}}
                        @include('teacher.analyses.partials.monthly-chart', [
                            'points' => $trend['absent'],
                            'rateLabel' => '欠席率',
                            'rateColor' => '#E47F78'
                        ])

                    </div>

                    <p class="muted">
                        出席率・遅刻率・欠席率は、公欠を除いたコマのうちの割合です
                        （出席率と欠席率を足すと100%。遅刻は出席に含みます）。
                        公欠率は、すべてのコマのうちの割合です。
                    </p>
                </div>

                {{-- 月別出席率一覧 --}}
                <div class="tab-panel">
                    <div class="list-table">
                        <table>
                            <thead>
                                <tr>
                                    <th>名前</th>
                                    @foreach ($months as $label)
                                        <th>{{ $label }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($students as $student)
                                    <tr>
                                        <td>
                                            <a href="{{ route('teacher.analyses.student', $student) }}">
                                                {{ $student->name }}
                                            </a>
                                        </td>
                                        @foreach (array_keys($months) as $month)
                                            @include('teacher.analyses.partials.rate-cell', [
                                                'cell' => $studentRows[$student->id]['months'][$month]
                                            ])
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="{{ count($months) + 1 }}">いません</td>
                                    </tr>
                                @endforelse
                            </tbody>
                            <caption class="desc">
                                <p>
                                    <span></span>
                                    出席率が7割未満の月＆先月より10ポイント以上下がった月
                                </p>
                            </caption>
                        </table>
                    </div>
                </div>

                {{-- これまでの出席 --}}
                <div class="tab-panel" id="history">

                    @include('partials.week-nav', [
                        'anchor' => 'history',
                        'weekUrl' => fn (string $date): string => route('teacher.analyses.class', [$class, 'date' => $date, 'tab' => 'history']),
                        'hasNextWeek' => $historyHasNextWeek,
                        'maxDate' => $historyMaxDate,
                    ])

                    @if ($history['days'] === [])
                        <p class="muted">
                            この週は、出欠を表示する授業がありません。
                        </p>
                    @elseif ($students->isEmpty())
                        <p class="muted">
                            生徒がいません。
                        </p>
                    @else
                        <div class="list-table history-table">
                            <table>
                                <thead>
                                    <tr>
                                        <th rowspan="2">名前</th>
                                        @foreach ($history['days'] as $day)
                                            <th colspan="{{ count($day['periods']) }}">
                                                <a href="{{ route('teacher.classes.show', [$class, 'date' => $day['date']->toDateString()]) }}">
                                                    {{ $day['date']->format('m/d') }}（{{ \App\Models\Subject::DAYS[$day['date']->dayOfWeekIso] }}）
                                                </a>
                                            </th>
                                        @endforeach
                                    </tr>
                                    <tr>
                                        @foreach ($history['days'] as $day)
                                            @foreach ($day['periods'] as $period)
                                                @php($names = $day['subjects'][$period] ?? [])
                                                @if (count($names) > 1)
                                                    <th title="{{ implode('・', $names) }}">
                                                        {{ $period }}限
                                                        <span class="subject-name">選択授業</span>
                                                    </th>
                                                @else
                                                    <th>
                                                        {{ $period }}限
                                                        <span class="subject-name">{{ $names[0] ?? '' }}</span>
                                                    </th>
                                                @endif
                                            @endforeach
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($students as $student)
                                        <tr>
                                            <td>
                                                <a href="{{ route('teacher.analyses.student', $student) }}">
                                                    {{ $student->name }}
                                                </a>
                                            </td>

                                            @foreach ($history['days'] as $day)
                                                @foreach ($day['periods'] as $period)
                                                    @php($cell = $history['cells'][$student->id][$day['date']->toDateString().'|'.$period] ?? \App\Services\AttendanceHistory::CELL_OFF)

                                                    @switch($cell)
                                                        @case('absent')
                                                            <td class="absent">欠席</td>
                                                            @break

                                                        @case(\App\Services\AttendanceHistory::CELL_MISSING)
                                                            <td class="absent" title="記録なし（受付が終わっても、顔認証・入校証の記録がありませんでした）">
                                                                欠席
                                                            </td>
                                                            @break

                                                        @case(\App\Services\AttendanceHistory::CELL_OFF)
                                                            <td class="off" title="このコマを受けない（受けていない授業・休学中・退学後・授業変更）">
                                                                －
                                                            </td>
                                                            @break

                                                        @case(\App\Enums\AttendanceStatus::UNRECORDED)
                                                            <td class="unrecorded">未記録</td>
                                                            @break

                                                        @default
                                                            <td>
                                                                {{ \App\Enums\AttendanceStatus::tryFrom($cell)?->label() ?? '－' }}
                                                            </td>
                                                    @endswitch
                                                @endforeach
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <p class="muted">
                            「－」は、そのコマを受けない生徒（受けていない授業・休学中・退学後・クラスの授業変更）です。
                            「未記録」は、まだ出欠を取っていないコマです。
                            「選択授業」は、生徒によって受ける授業が違うコマです。
                        </p>
                    @endif
                </div>

                {{-- 時限ごとの出席率 --}}
                <div class="tab-panel">
                    <div class="list-table">
                        <table>
                            <thead>
                                <tr>
                                    <th>時限</th>
                                    @foreach ($months as $label)
                                        <th>{{ $label }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($periodRows as $period => $row)
                                    <tr>
                                        <td>{{ $period }}限</td>
                                        @foreach (array_keys($months) as $month)
                                            @include('teacher.analyses.partials.rate-cell', [
                                                'cell' => $row['months'][$month],
                                                'highlight' => false
                                            ])
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="{{ count($months) + 1 }}">
                                            まだ出席の記録がありません
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                            <caption class="desc">
                                <p>
                                    <span></span>
                                    出席率が7割未満の月＆先月より10ポイント以上下がった月
                                </p>
                            </caption>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </main>

@endsection
