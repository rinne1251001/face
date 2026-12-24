@extends('layouts.app')
@section('title', '教師ホーム')

@push('styles')
    <style nonce="{{ Vite::cspNonce() }}">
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

        {{-- 確認が必要な打刻（回線が切れていて、あとから届いたもの）。担当授業の、直近の分だけ。出席一覧で確認済みにすると消える --}}
        @if ($reviews->isNotEmpty())
            <section class="my-8">
                <h2>要確認の打刻（直近{{ $reviewDays }}日）</h2>
                <p class="muted">あとから届いた打刻、記録と食い違う打刻、入校証だけの打刻などです。出席一覧で出欠を確かめてください。</p>
                <div class="table-container">
                    <table>
                        <thead>
                            <tr><th>日付</th><th>授業名</th><th>件数</th><th>操作</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($reviews as ['subject' => $subject, 'date' => $reviewDate, 'total' => $total])
                                <tr>
                                    <td>{{ $reviewDate->format('n月j日') }}</td>
                                    <td>{{ $subject->name }}</td>
                                    <td>{{ $total }}件</td>
                                    <td>
                                        <a class="btn-action" href="{{ route('teacher.subjects.attendance', ['subject' => $subject, 'date' => $reviewDate->toDateString()]) }}">出席一覧で確認する</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($todayRows->isNotEmpty())
            <section class="mt-8">
                <h2>今日の授業</h2>
                <div class="table-container">
                    <table>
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
                                            <a class="edit-button" href="{{ route('teacher.checkin.show', [$subject, 'period' => $period]) }}">顔認証で出席を取る</a>
                                            <a class="edit-button" href="{{ route('teacher.subjects.show', [$subject, 'period' => $period]) }}">出席一覧・手動登録</a>
                                            <a class="edit-button" href="{{ route('teacher.remote-links.create', ['subject' => $subject->id, 'date' => $today->toDateString(), 'period' => $period]) }}">出席URL発行</a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <div class="page-header mt-16" id="my-classes">
            <h1>担当クラス</h1>
        </div>

        {{-- 受け持ちクラスの週のカレンダー（クラスごと。担当の先生にかかわらず、そのクラスが受ける授業） --}}
        @forelse ($classWeeks as ['label' => $label, 'week' => $week])
            <section>
                <h2 class="table-cnt">{{ $label }}</h2>
                @include('partials.week-calendar', [
                    'week' => $week,
                    'anchor' => 'my-classes',
                    'weekUrl' => $weekUrl,
                    'subjectUrl' => $subjectUrl,
                ])
            </section>
        @empty
            <p class="note">この週の担当クラスはありません。</p>
        @endforelse

        @if ($classes->isEmpty())
            <p class="note">担当クラスはありません。</p>
        @endif
            
    </div>
</main>
@endsection