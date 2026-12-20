@extends('layouts.app')
@section('title', $class->name . 'の分析詳細')
@section('content')

    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>{{ $class->name }}の分析詳細</h1>
            </div>

            <div class="tabs">

                <div class="tab-scroll">
                    <div class="tab-list">
                        <label class="tab-label"><input type="radio" name="tab" checked>カレンダー</label>
                        <label class="tab-label"><input type="radio" name="tab">生徒の出席率一覧</label>
                        <label class="tab-label"><input type="radio" name="tab">時限ごとの出席率</label>
                        <span class="tab-indicator" aria-hidden="true"></span>
                    </div>
                </div>

                <div class="tab-panel" id="calendar">
                    @include('partials.week-calendar', [
                        'anchor' => 'calendar',
                        'weekUrl' => fn (string $date): string => route('teacher.analyses.class', [$class, 'date' => $date]),
                        'subjectUrl' => fn (int $id): ?string => in_array($id, $mySubjectIds, true) ? route('teacher.subjects.show', $id) : null,
                    ])
                </div>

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
                                        <td><a href="{{ route('teacher.analyses.student', $student) }}">{{ $student->name }}</a></td>
                                        @foreach (array_keys($months) as $month)
                                            @include('teacher.analyses.partials.rate-cell', ['cell' => $studentRows[$student->id]['months'][$month]])
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ count($months) + 1 }}">いません</td></tr>
                                @endforelse
                            </tbody>
                            <caption class="desc">
                                <p><span></span>出席率が7割未満の月＆先月より10ポイント以上下がった月</p>
                            </caption>
                        </table>
                    </div>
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
                                            @include('teacher.analyses.partials.rate-cell', ['cell' => $row['months'][$month], 'highlight' => false])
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
            </div>
        </div>
    </main>

@endsection