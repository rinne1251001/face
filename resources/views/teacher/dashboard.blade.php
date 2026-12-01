@extends('layouts.app')
@section('title', '教師ホーム')

@push('styles')
    <style>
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

        /* 変則授業（管理者のスケジュールと同じ） */
        .calendar .special {
            color: var(--color-accent);
            font-weight: bold;
        }

        .calendar th small {
            display: block;
            font-size: 0.75em;
            font-weight: normal;
        }

        .teacher-card {
            margin-bottom: 20px;
        }

        .teacher-card h2 {
            margin: 0 0 10px;
        }

        .teacher-empty {
            margin: 0;
            padding: 16px;
            border: 1px solid var(--color-font-light);
            border-radius: 8px;
            background: var(--color-bg);
        }

        .teacher-table-wrapper {
            overflow-x: auto;
            border: 1px solid var(--color-font-light);
            border-radius: 8px;
            background: var(--color-bg);
        }

        .teacher-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 14px;
        }

        .teacher-table th {
            padding: 12px 16px;
            border-bottom: 1px solid var(--color-font-light);
            background: var(--color-bg);
            color: var(--color-font-light);
            font-weight: 600;
            white-space: nowrap;
        }

        .teacher-table td {
            padding: 12px 16px;
            border-bottom: 1px solid var(--color-bg);
            vertical-align: middle;
        }

        .teacher-table tr:last-child td {
            border-bottom: none;
        }

        .teacher-table tr:hover {
            background: var(--color-bg);
        }
    </style>
@endpush

@section('content')
<main class="main">
    <div class="content-wrapper">
        {{-- id … 週を移ったあと、ここに戻ってくる（ページの上に戻らないように） --}}
        <div class="page-header" id="my-subjects">
            <h1>担当授業</h1>
        </div>

        {{-- 自分が担当する授業の週のカレンダー（◀ ▶ で週を移る） --}}
        @include('partials.week-calendar', ['week' => $subjectWeek, 'anchor' => 'my-subjects'])

        <section class="teacher-card">
            <h2>今日の授業</h2>
            @if ($todayRows->isEmpty())
                <p class="muted teacher-empty">今日の担当授業はありません。</p>
            @else
                <div class="teacher-table-wrapper">
                    <table class="teacher-table">
                        <thead>
                            <tr><th>時限</th><th>授業名</th><th>出席（遅刻を含む）</th><th>操作</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($todayRows as ['subject' => $subject, 'period' => $period])
                                <tr>
                                    <td>{{ $period }}限</td>
                                    <td>{{ $subject->name }}</td>
                                    <td>{{ $presentCounts["{$subject->id}-{$period}"] ?? 0 }} / {{ $subject->students_count }}人</td>
                                    <td>
                                        <div class="button-group">
                                            <a class="btn-action" href="{{ route('teacher.checkin.show', [$subject, 'period' => $period]) }}">顔認証で出席を取る</a>
                                            <a class="btn-action" href="{{ route('teacher.subjects.show', [$subject, 'period' => $period]) }}">出席一覧・手動登録</a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="teacher-card">
            <h2>担当授業</h2>
            <div class="teacher-table-wrapper">
                <table class="teacher-table">
                    <thead>
                        <tr><th>曜日・時限</th><th>授業名</th><th>受講生徒数</th><th>操作</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($subjects as $subject)
                            <tr>
                                <td>{{ $subject->schedule_label }}</td>
                                <td>{{ $subject->name }}</td>
                                <td>{{ $subject->students_count }}人</td>
                                <td><a class="btn-action" href="{{ route('teacher.subjects.show', $subject) }}">出席一覧</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="4">担当授業が設定されていません。管理者に設定を依頼してください。</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <div class="page-header" id="my-classes">
            <h1>担当クラス</h1>
        </div>

        {{-- 受け持ちクラスの週のカレンダー（クラスごと。担当の先生にかかわらず、そのクラスが受ける授業） --}}
        @forelse ($classWeeks as ['label' => $label, 'week' => $week])
            <section class="teacher-card">
                <h2>{{ $label }}</h2>
                @include('partials.week-calendar', ['week' => $week, 'anchor' => 'my-classes'])
            </section>
        @empty
            <p class="muted teacher-empty">この週の受け持ちクラスはありません。</p>
        @endforelse

        <section class="teacher-card">
            <h2>受け持ちクラス</h2>
            
            @if ($classes->isEmpty())
                <p class="muted teacher-empty">受け持ちクラスはありません。</p>
            @else
                <div class="teacher-table-wrapper">
                    <table class="teacher-table">
                        <thead>
                            <tr><th>クラス</th><th>在籍生徒数</th><th>操作</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($classes as $schoolClass)
                                <tr>
                                    <td>{{ $schoolClass->name }}</td>
                                    <td>{{ $schoolClass->students_count }}人</td>
                                    <td><a class="btn-action" href="{{ route('teacher.classes.show', $schoolClass) }}">出席状況</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
</main>
@endsection