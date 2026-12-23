@extends('layouts.app')
@section('title', $student->name . 'の分析詳細')
@push('styles')
    <style nonce="{{ Vite::cspNonce() }}">

    </style>
@endpush
@section('content')

    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>{{ $student->name }}の分析詳細</h1>
            </div>

            <div class="table-container">
                <table>
                    {{-- 出席番号・クラス・担任は、今年度の在籍の値 --}}
                    <tr><th>名前</th><td>{{ $student->name }}（{{ $student->furigana }}）</td></tr>
                    <tr><th>学籍番号</th><td>{{ $student->student_number }}</td></tr>
                    <tr><th>出席番号</th><td>{{ $enrollment?->attend_number ?? '未定' }}</td></tr>
                    <tr><th>クラス</th><td>{{ $enrollment?->schoolClass?->name ?? '未定' }}</td></tr>
                    <tr><th>担任</th><td>{{ $enrollment?->schoolClass?->teachers->pluck('name')->join('・') ?: '未定' }}</td></tr>
                    <tr><th>出席率</th><td>{{ $overall === null ? '—' : $overall.'%' }}</td></tr>
                </table>
            </div>
            @if ($ownSubjectsOnly)
                <p class="muted">担任ではないため、出席率は、あなたが担当している授業の分だけで数えています。</p>
            @endif

            <div class="tabs mt-8">
                <div class="tab-scroll">
                    <div class="tab-list">
                        <label class="tab-label"><input type="radio" name="tab" checked>カレンダー</label>
                        <label class="tab-label"><input type="radio" name="tab">時限ごとの出席率</label>
                        <label class="tab-label"><input type="radio" name="tab">授業の出席率一覧</label>
                        <span class="tab-indicator" aria-hidden="true"></span>
                    </div>
                </div>

                <div class="tab-panel" id="calendar">
                    @include('partials.week-calendar', [
                        'anchor' => 'calendar',
                        'weekUrl' => fn (string $date): string => route('teacher.analyses.student', [$student, 'date' => $date]),
                        'subjectUrl' => fn (int $id): ?string => in_array($id, $mySubjectIds, true) ? route('teacher.subjects.show', $id) : null,
                    ])
                </div>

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
                                            @include('teacher.analyses.partials.rate-cell', ['cell' => $row['months'][$month]])
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ count($months) + 1 }}">まだ出席の記録がありません</td></tr>
                                @endforelse
                            </tbody>
                            <caption class="desc">
                                <p><span></span>出席率が7割未満の月＆先月より10ポイント以上下がった月</p>
                            </caption>
                        </table>
                    </div>
                </div>

                <div class="tab-panel">
                    {{-- 出席率が7割未満のセルと、先月より10ポイント以上下がった月のセルは、背景に色が付く（partials.rate-cell） --}}
                    <div class="list-table">
                        <table>
                            <thead>
                                <tr>
                                    <th>名前</th>
                                    <th>全体</th>
                                    @foreach ($months as $label)
                                        <th>{{ $label }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($subjects as $subject)
                                    <tr>
                                        {{-- 途中で受講をやめた授業は、最後の日を添える（出席率は、受けていた間の分） --}}
                                        <td>{{ $subject->name }}@isset($endedOn[$subject->id])<span class="note">（{{ \Carbon\CarbonImmutable::parse($endedOn[$subject->id])->format('n/j') }}まで受講）</span>@endisset</td>
                                        @include('teacher.analyses.partials.rate-cell', ['cell' => $subjectRows[$subject->id]['overall']])
                                        @foreach (array_keys($months) as $month)
                                            @include('teacher.analyses.partials.rate-cell', ['cell' => $subjectRows[$subject->id]['months'][$month]])
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ count($months) + 2 }}">いません</td></tr>
                                @endforelse
                            </tbody>
                            <caption class="desc">
                                <p><span></span>出席率が7割未満の月＆先月より10ポイント以上下がった月</p>
                            </caption>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </main>

@endsection