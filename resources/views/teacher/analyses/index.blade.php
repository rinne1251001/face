@extends('layouts.app')
@section('title', '分析一覧')

@section('content')

    <main class="main">
        <div class="content-wrapper">

            <div style="display: grid; gap: 100px; grid-template-columns: minmax(0, 1fr);">
                <div>
                    @if($classes->isNotEmpty())
                        <div style="display: grid; gap: 40px;">
                            @foreach($classes as $class)
                                @php
                                    $today = $classCharts[$class->id]['today']; // 今日の出席・遅刻・公欠・欠席の数と出席率
                                @endphp
                                <div>
                                    <div class="page-header">
                                        <h1>{{ $class->name }}</h1>
                                        <div>
                                            <a class="btn-action" href="{{ route('teacher.analyses.class', $class) }}">詳しく見る</a>
                                        </div>
                                    </div>

                                    <div style="display: grid; row-gap: 40px; grid-template-columns: repeat(auto-fit, minmax(min(300px, 100%), 1fr));">
                                        @include('teacher.analyses.partials.monthly-chart', ['points' => $classCharts[$class->id]['points']])

                                        @if ($today['total'] > 0)
                                            {{-- 件数を CSS 変数で渡すと、割合は CSS が計算して塗り分ける --}}
                                            <figure class="donut-chart" style="--attend: {{ $today['present'] }}; --late: {{ $today['late'] }}; --official: {{ $today['excused'] }}; --absent: {{ $today['absent'] }};">
                                                <div style="color: var(--color-main); font-weight: bold; font-size: 1.4em; transform: translateY(40%);">今日の出席率</div>

                                                <div style="position: relative; max-width: 100%;">
                                                    <div class="donut-chart__ring" role="img" aria-label="出欠の内訳：出席 {{ $today['present'] }}件、遅刻 {{ $today['late'] }}件、公欠 {{ $today['excused'] }}件、欠席 {{ $today['absent'] }}件"></div>
                                                    <div style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); color: var(--color-main); font-weight: bold; display: flex; gap: 5px; align-items: baseline;">
                                                        {{-- 全員が公欠のときは、出席率を出せないので「—」 --}}
                                                        <span style="font-size: 2em;">{{ $today['rate'] ?? '—' }}</span>@if ($today['rate'] !== null)<span style="font-size: 1.5em;">%</span>@endif
                                                    </div>
                                                </div>

                                                <ul class="donut-chart__legend">
                                                    <li class="is-attend">出席</li>
                                                    <li class="is-late">遅刻</li>
                                                    <li class="is-official">公欠</li>
                                                    <li class="is-absent">欠席</li>
                                                </ul>
                                            </figure>
                                        @else
                                            {{-- 今日の授業がまだない（または休み）とき。0件だと円グラフの割合を計算できないので出さない --}}
                                            <figure class="donut-chart">
                                                <div style="color: var(--color-main); font-weight: bold; font-size: 1.4em;">今日の出席率</div>
                                                <p>今日はまだ出席の記録がありません。</p>
                                            </figure>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="page-header">
                            <h1>クラス分析</h1>
                        </div>
                        <p>受け持ちクラスはありません</p>
                    @endif
                </div>

                <div>
                    <div class="page-header">
                        <h1>授業分析</h1>
                    </div>
                    @if($subjects->isNotEmpty())
                        <div style="display: grid; row-gap: 40px; grid-template-columns: repeat(auto-fit, minmax(min(300px, 100%), 1fr));">
                            @foreach($subjects as $subject)
                                <div style="min-width: 0;">
                                    <div>
                                        <a href="{{ route('teacher.analyses.subject', $subject) }}">{{ $subject->name }}</a>
                                        <span style="font-size: 0.85em;">（{{ $subject->schedule_label }}）</span>
                                    </div>

                                    <div>
                                        @include('teacher.analyses.partials.monthly-chart', ['points' => $subjectCharts[$subject->id]])
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p>受け持ち授業はありません</p>
                    @endif
                </div>
            </div>
        </div>
    </main>

@endsection