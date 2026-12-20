@extends('layouts.app')
@section('title', $subject->name . 'の分析詳細')
@section('content')

    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>{{ $subject->name }}の分析詳細</h1>
            </div>

            <div class="tabs">
                <div class="tab-scroll">
                    <div class="tab-list">
                        <label class="tab-label"><input type="radio" name="tab" checked>時限ごとの出席率</label>
                        <label class="tab-label"><input type="radio" name="tab">曜日×時限ごとの出席率</label>
                        <label class="tab-label"><input type="radio" name="tab">生徒の出席率一覧</label>
                        <span class="tab-indicator" aria-hidden="true"></span>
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

                <div class="tab-panel">
                    <div class="list-table">
                        <table>
                            <thead>
                                <tr>
                                    <th>時限</th>
                                    @foreach ($weekdays as $label)
                                        <th>{{ $label }}</th>
                                    @endforeach
                                    <th>全体</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($grid as $period => $row)
                                    <tr>
                                        <td>{{ $period }}限</td>
                                        @foreach ($row['days'] as $rate)
                                            <td>{{ $rate === null ? '—' : $rate.'%' }}</td>
                                        @endforeach
                                        <td>{{ $row['overall'] === null ? '—' : $row['overall'].'%' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ count($weekdays) + 2 }}">まだ出席の記録がありません</td></tr>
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
                                    <th>名前</th>
                                    <th>全体</th>
                                    @foreach ($months as $label)
                                        <th>{{ $label }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($students as $student)
                                    <tr>
                                        <td><a href="{{ route('teacher.analyses.student', $student) }}">{{ $student->name }}</a></td>
                                        @include('teacher.analyses.partials.rate-cell', ['cell' => $studentRows[$student->id]['overall']])
                                        @foreach (array_keys($months) as $month)
                                            @include('teacher.analyses.partials.rate-cell', ['cell' => $studentRows[$student->id]['months'][$month]])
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