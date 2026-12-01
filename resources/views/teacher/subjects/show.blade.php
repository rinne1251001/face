@extends('layouts.app')
@section('title', $subject->name)
@push('styles')
    <style>
        .table-container {
            overflow-x: auto;
            max-width: 100%;
        }
        .table-container table {
            border-collapse: collapse;
            width: 100%;
        }
        .table-container th {
            background-color: var(--color-main);
            color: var(--color-bg);
            border: 1px solid var(--color-bg);
            padding-block: 7px;
            padding-inline: 20px;
        }
        .table-container td {
            border: 1px solid var(--color-main);
            padding: 10px 20px;
        }
        .small {
            color: var(--color-font-light);
            font-size: 0.8em;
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
    </div>
</main>
@endsection