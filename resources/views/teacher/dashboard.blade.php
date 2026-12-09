@extends('layouts.app')
@section('title', '教師ホーム')

@push('styles')
    <style>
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

        {{-- 週のカレンダー（partials.week-calendar）に渡す関数
             週を移る先は教師のホーム。授業は、自分が担当する授業だけ詳細へのリンクにする（ほかの先生の授業の詳細は開けないため） --}}
        @php
            $weekUrl = fn (string $date): string => route('teacher.dashboard', ['date' => $date]);
            $subjectUrl = fn (int $id): ?string => in_array($id, $mySubjectIds, true) ? route('teacher.subjects.show', $id) : null;
        @endphp

        {{-- 自分が担当する授業の週のカレンダー（◀ ▶ で週を移る） --}}
        @include('partials.week-calendar', [
            'week' => $subjectWeek,
            'anchor' => 'my-subjects',
            'weekUrl' => $weekUrl,
            'subjectUrl' => $subjectUrl,
        ])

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

        <div class="page-header" id="my-classes">
            <h1>担当クラス</h1>
        </div>

        {{-- 受け持ちクラスの週のカレンダー（クラスごと。担当の先生にかかわらず、そのクラスが受ける授業） --}}
        @forelse ($classWeeks as ['label' => $label, 'week' => $week])
            <section class="teacher-card">
                <h2>{{ $label }}</h2>
                @include('partials.week-calendar', [
                    'week' => $week,
                    'anchor' => 'my-classes',
                    'weekUrl' => $weekUrl,
                    'subjectUrl' => $subjectUrl,
                ])
            </section>
        @empty
            <p class="muted teacher-empty">この週の受け持ちクラスはありません。</p>
        @endforelse

        @if ($classes->isEmpty())
            <p class="muted teacher-empty">担当クラスはありません。</p>
        @endif
            
    </div>
</main>
@endsection