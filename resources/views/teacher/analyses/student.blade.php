@extends('layouts.app')
@section('title', $student->name . 'の分析詳細')
@push('styles')
    <style nonce="{{ Vite::cspNonce() }}">
        .similar-title { margin-bottom: 8px; font-size: 1.2em; font-weight: bold; }
        /* 推移が似ている卒業生・退学生：1人分（左に表、右にグラフ。幅が足りなければ縦に並べる） */
        .similar-leaver {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(400px, 100%), 1fr));
            gap: 24px 32px;
            align-items: start;
            margin-top: 40px;
        }
        /* 登校時間：1か月分（月の名前を押すと、開く・閉じる） */
        .arrival-month { margin-bottom: 20px; }
        /* 狭い画面でも、日付を折り返さず、3列が収まるように */
        .arrival-month .list-table :is(th, td) { padding-inline: 12px; }
        .arrival-month .list-table td:first-child { white-space: nowrap; }
        .arrival-month summary { margin-bottom: 8px; font-weight: bold; cursor: pointer; }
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
                    <div class="tab-list" style="--tab-count: 5;">
                        <label class="tab-label"><input type="radio" name="tab" checked>カレンダー</label>
                        <label class="tab-label"><input type="radio" name="tab">推移</label>
                        <label class="tab-label"><input type="radio" name="tab">時限ごとの出席率</label>
                        <label class="tab-label"><input type="radio" name="tab">登校時間</label>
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

                    <hr>

                    {{-- 現時点で推移が似ている卒業生・退学生（SimilarLeavers。同じ学年だった年度の推移と比べる。名前・学籍番号は出さない） --}}
                    <h2 class="similar-title">現時点で推移が似ている卒業生・退学生</h2>

                    @if ($similar === null)
                        <p class="muted">担任ではないため、表示しません（あなたの担当授業の分だけの推移とは、比べられないため）。</p>
                    @elseif (! $similar['enough'])
                        <p class="muted">今年度の出席の記録が{{ \App\Services\SimilarLeavers::MIN_MONTHS }}か月分たまると、表示します。</p>
                    @else
                        <p class="muted">
                            過去の生徒が同じ学年だった年度の推移と、今年度の記録がある月どうしを比べて、差が小さい順に{{ \App\Services\SimilarLeavers::COUNT }}人まで出しています。
                            推移が似ているというだけで、この生徒の卒業・退学を予測するものではありません。
                        </p>

                        @forelse ($similar['leavers'] as $leaver)
                            <div class="similar-leaver">
                                <div class="table-container">
                                    <table>
                                        <tr><th>入学年</th><td>{{ $leaver['entered'] }}年度</td></tr>
                                        <tr><th>卒業・退学年</th><td>{{ $leaver['left'] }}年度（{{ $leaver['label'] }}）</td></tr>
                                        {{-- 退学は、年度の途中のこともあるので「○年目まで」 --}}
                                        <tr><th>在学年数</th><td>{{ $leaver['years'] }}{{ $leaver['result'] === \App\Enums\EnrollmentResult::Withdrawn->value ? '年目まで' : '年' }}</td></tr>
                                        <tr><th>学科</th><td>{{ $leaver['department'] }}</td></tr>
                                    </table>
                                </div>
                                @include('teacher.analyses.partials.trend-chart', [
                                    'trend' => $leaver['trend'],
                                    'chartTitle' => "{$leaver['year']}年度（{$leaver['grade']}年生のとき）の推移",
                                    'chartNote' => "いままでの月の差：平均{$leaver['gap']}ポイント",
                                    'nowLabel' => $nowLabel,
                                ])
                            </div>
                        @empty
                            @if ($similar['complete'])
                                <p>推移が似ている卒業生・退学生は、見つかりませんでした。</p>
                            @endif
                        @endforelse

                        @unless ($similar['complete'])
                            <p class="muted">過去の年度のうち、まだ集計していない年度があります。夜のあいだに集計するので、その年度の生徒とは、明日から比べます。</p>
                        @endunless
                    @endif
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

                {{-- 登校時間（ArrivalTimes）：その日に、はじめて出席を取った（打刻した）時刻。月ごとに分けて、新しい日から --}}
                <div class="tab-panel">
                    @if ($arrivals === null)
                        <p class="muted">担任ではないため、表示しません（あなたの担当授業の分だけでは、その日の最初の時刻がわからないため）。</p>
                    @elseif ($arrivals === [])
                        <p>まだ授業がありません。</p>
                    @else
                        @foreach ($arrivals as $month => $days)
                            <details class="arrival-month" @if ($loop->first) open @endif>
                                <summary>{{ $months[$month] ?? $month }}</summary>
                                <div class="list-table">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>日付</th>
                                                <th>開始時限</th>
                                                <th>登校時間</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($days as $day)
                                                <tr>
                                                    <td>{{ $day['date']->format('n/j') }}（{{ \App\Models\Subject::DAYS[$day['date']->dayOfWeekIso] }}）</td>
                                                    <td>{{ $day['period'] }}限</td>
                                                    <td>
                                                        {{ $day['time'] ?? '—' }}
                                                        @if ($day['url'])
                                                            <span class="note">（出席URL）</span>
                                                        @elseif ($day['manual'])
                                                            <span class="note">（手動の出席）</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        @endforeach
                        <p class="muted">
                            登校時間は、その日にはじめて出席を取った時刻です。開始時限は、その日の最初の授業の時限です。
                            「—」は、時刻がわからない日です（欠席・公欠・まだ出席を取っていない日と、先生が手動で出席にした日）。
                        </p>
                    @endif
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