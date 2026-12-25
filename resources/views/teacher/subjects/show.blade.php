@extends('layouts.app')
@section('title', $subject->name)
@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
    .absent {
        background-color: color-mix(in srgb, var(--color-accent), var(--color-bg) 20%);
        color: var(--color-bg);
        font-weight: bold;
    }
    /* これまでの出席：日が多いときは横にスクロールし、名前の列は残す */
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
    /* 名前の列（左に固定するのと、白い背景は app.css の .list-table が付ける） */
    .history-table tbody td:first-child {
        text-align: left;
    }
    /* 2行目の見出しの先頭は時限（名前は1行目の rowspan）。app.css の「先頭の列」の決まりを外す */
    .history-table thead tr + tr > :first-child {
        position: static;
        border-left-width: 0;
        min-width: 0;          /* 狭い画面で 6em 以上にしない */
        white-space: nowrap;   /* ほかの時限の見出しと同じく、折り返さない */
    }
    .history-table .off,
    .history-table .unrecorded {
        color: var(--color-font-light);
    }
    .history-pager {
        display: flex;
        gap: 8px;
        align-items: center;
    }
</style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $subject->name }}</h1>
            <div>
                <a class="btn" href="{{ route('teacher.subjects.attendance', $subject) }}">今日の出席一覧</a>
                @if ($checkinPeriod !== null)
                    <a class="btn" href="{{ route('teacher.checkin.show', [$subject, 'period' => $checkinPeriod]) }}">出席を取る</a>
                @endif
            </div>
        </div>

        <div class="table-container">
            <table>
                <tr>
                    <th>開講時限</th><td>{{ $subject->schedule_label ?: '（毎週の時間割なし）' }}</td>
                </tr>
                <tr>
                    <th>学年</th><td>{{ $subject->grade ? "{$subject->grade}年" : '－' }}</td>
                </tr>
                <tr>
                    <th>受講生徒数</th><td>{{ $studentsCount }}人</td>
                </tr>
                <tr>
                    {{-- クラスごとの人数（この授業の年度のクラス）。例：1T1（16人）・1T2（3人） --}}
                    <th>クラス</th>
                    <td>{{ collect($classCounts)->map(fn ($count, $className) => "{$className}（{$count}人）")->implode('・') ?: '－' }}</td>
                </tr>
                <tr>
                    <th>期間</th>
                    <td>
                        {{ $start->format('Y年n月j日') }}～{{ $end->format('Y年n月j日') }}
                        <span class="small">（{{ $year->label }}）</span>
                    </td>
                </tr>
                <tr>
                    {{-- コマ＝時限の数（2時限続く授業は2コマ）。祝日・休校・振替・変則授業・授業変更を反映 --}}
                    <th>授業数</th>
                    <td>
                        全{{ $lessonsTotal }}コマ（今日まで {{ $lessonsSoFar }}コマ）
                        <span class="small">うち出欠を取ったコマ {{ $lessonsHeld }}</span>
                    </td>
                </tr>
                <tr>
                    {{-- 分析の画面と同じ数え方：（出席＋遅刻）÷（出欠を取ったコマの、のべ人数 − 公欠） --}}
                    <th>出席率</th>
                    <td>
                        @if ($summary['rate'] === null)
                            －<span class="small">（まだ出欠を取っていません）</span>
                        @else
                            {{ $summary['rate'] }}%
                            <span class="small">出席 {{ $summary['present'] }}・遅刻 {{ $summary['late'] }}・公欠 {{ $summary['excused'] }}・欠席 {{ $summary['absent'] }}（のべ人数）</span>
                            <a class="btn-action" href="{{ route('teacher.analyses.subject', $subject) }}">分析を見る</a>
                        @endif
                    </td>
                </tr>
            </table>
        </div>

        {{-- これまでの出席（新しい日から）。日付を押すと、その日の出席一覧（出欠の変更）を開く
             出欠の決め方は、出席率と同じ（AttendanceHistory::lessonCells()）
               記録がない生徒は、出欠を取って受付が終わったコマなら「欠席」、まだ出欠を取っていないコマなら「未記録」 --}}
        <section class="mt-8" id="history">
            @if ($history['days'] === [])
                <p class="muted">まだ授業がありません。</p>
            @elseif ($historyStudents->isEmpty())
                <p class="muted">受講生がいません。</p>
            @else
                <div class="list-table history-table">
                    <table>
                        <thead>
                            <tr>
                                <th rowspan="2">名前</th>
                                @foreach ($history['days'] as $day)
                                    <th colspan="{{ count($day['periods']) }}">
                                        <a href="{{ route('teacher.subjects.attendance', [$subject, 'date' => $day['date']->toDateString()]) }}">{{ $day['date']->format('m/d') }}（{{ \App\Models\Subject::DAYS[$day['date']->dayOfWeekIso] }}）</a>
                                    </th>
                                @endforeach
                            </tr>
                            <tr>
                                @foreach ($history['days'] as $day)
                                    @foreach ($day['periods'] as $period)
                                        <th>{{ $period }}限</th>
                                    @endforeach
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($historyStudents as $student)
                                <tr>
                                    <td>
                                        @can('viewAnalysis', $student)
                                            <a href="{{ route('teacher.analyses.student', $student) }}">{{ $student->name }}</a>
                                        @else
                                            {{ $student->name }}
                                        @endcan
                                    </td>
                                    @foreach ($history['days'] as $day)
                                        @foreach ($day['periods'] as $period)
                                            @php($cell = $history['cells'][$student->id][$day['date']->toDateString().'|'.$period] ?? \App\Enums\AttendanceStatus::UNRECORDED)
                                            @switch($cell)
                                                @case('absent')
                                                    <td class="absent">欠席</td>
                                                    @break
                                                @case(\App\Services\AttendanceHistory::CELL_MISSING)
                                                    <td class="absent" title="記録なし（受付が終わっても、顔認証・入校証の記録がありませんでした）">欠席</td>
                                                    @break
                                                @case(\App\Services\AttendanceHistory::CELL_OFF)
                                                    <td class="off" title="このコマを受けない（休学中・退学後・授業変更）">－</td>
                                                    @break
                                                @case(\App\Enums\AttendanceStatus::UNRECORDED)
                                                    <td class="unrecorded">未記録</td>
                                                    @break
                                                @default
                                                    <td>{{ \App\Enums\AttendanceStatus::tryFrom($cell)?->label() ?? '－' }}</td>
                                            @endswitch
                                        @endforeach
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{-- ページ送り --}}
                @include('partials.pagination', ['paginator' => $historyPages])
                <p class="muted">「－」は、そのコマを受けない生徒（休学中・退学後・クラスの授業変更）です。「未記録」は、まだ出欠を取っていないコマです。</p>
            @endif
        </section>
    </div>
</main>
@endsection