{{-- 出席率・公欠率・遅刻率・欠席率の4本を、1つにまとめた折れ線グラフ（線と点の引き方は、resources/css/app.css の .line-chart）
     $trend … AttendanceStats::monthlyTrend() と同じ形（'present'・'excused'・'late'・'absent' => [['label' => '4月', 'rate' => 92], ['label' => '5月', 'rate' => null], ...]）
     省略できるもの：
     $chartTitle … 見出し
     $chartNote  … 見出しの下に添える説明
     $nowLabel   … 「現時点」の縦線を引く月（'12月' など。その右側が、いまの生徒にはまだ来ていない時期）
     点の形を線ごとに変えてある（色だけで見分けなくてもよいように）。割合の数字は、グラフに重ねると読めないので、月に合わせたときと、下の表に出す
     記録がない月（夏休みなど）は点を打たず、その前後の点を線でつなぐ --}}
@php
    $chartTitle ??= '出席率・公欠率・遅刻率・欠席率の推移';
    $chartNote ??= null;
    $nowLabel ??= null;
    // [名前, 色, 点の形]（色は、上の4つのグラフと同じ）。あとに書いた線が上に重なる
    $lines = [
        'present' => ['出席率', '#667DB5', 'circle'],
        'excused' => ['公欠率', '#78A994', 'square'],
        'late' => ['遅刻率', '#E3B65C', 'triangle'],
        'absent' => ['欠席率', '#E47F78', 'diamond'],
    ];
    $labels = array_column($trend['present'], 'label');
    $count = count($labels);
    $nowIndex = $nowLabel === null ? false : array_search($nowLabel, $labels, true);
    $percent = fn (?int $rate): string => $rate === null ? '—' : $rate.'%';
@endphp
@once
    @push('styles')
        <style nonce="{{ Vite::cspNonce() }}">
            .trend-chart { min-width: 0; max-width: 520px; margin: 0; }
            .trend-chart figcaption { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 10px; }
            .trend-note { font-size: 13px; }
            .trend-legend { display: flex; flex-wrap: wrap; gap: 4px 18px; margin: 10px 0 0; padding: 0; list-style: none; font-size: 13px; }
            .trend-legend li { display: flex; align-items: center; gap: 6px; }

            /* 点の形（凡例・表示した数字・折れ線の点で同じ） */
            .trend-mark { display: inline-block; flex: none; width: 10px; height: 10px; background: var(--color); }
            .trend-mark.circle, .trend-chart .circle li::after { border-radius: 50%; clip-path: none; }
            .trend-mark.square, .trend-chart .square li::after { border-radius: 0; clip-path: inset(6%); }
            .trend-mark.triangle, .trend-chart .triangle li::after { border-radius: 0; clip-path: polygon(50% 0, 100% 100%, 0 100%); }
            .trend-mark.diamond, .trend-chart .diamond li::after { border-radius: 0; clip-path: polygon(50% 0, 100% 50%, 50% 100%, 0 50%); }

            .trend-chart .line-chart { --line: 2px; --dot-size: 9px; max-width: none; padding: 26px 24px 34px 52px; }
            .trend-chart .lc-x li, .trend-chart .lc-y li { color: color-mix(in srgb, var(--color-font) 70%, var(--color-bg)); }
            .trend-chart .lc-y li { right: calc(100% + 12px); }

            /* 狭い画面では、月の名前を1つおきに出す（くっつくので） */
            @@container (max-width: 300px) { .trend-chart .lc-x li:nth-child(even) { display: none; } }

            /* 現時点の縦線（ここより右は、いまの生徒にはまだ来ていない時期） */
            .trend-now { position: absolute; top: -8px; bottom: 0; left: calc(var(--i) / (var(--count) - 1) * 100%); border-left: 1.5px dashed color-mix(in srgb, var(--color-font) 60%, var(--color-bg)); }
            .trend-now span { position: absolute; bottom: 100%; left: 0; translate: -50% 0; font-size: 11px; line-height: 1.2; white-space: nowrap; color: var(--color-font); }

            /* 月に合わせると出る、その月の割合 */
            .trend-months { position: absolute; inset: 0; }
            .trend-months li { position: absolute; top: 0; bottom: 0; left: calc((var(--i) - 0.5) / (var(--count) - 1) * 100%); width: calc(100% / (var(--count) - 1)); }
            .trend-months li:hover { background: color-mix(in srgb, var(--color-font) 6%, transparent); }
            .trend-tip { display: none; position: absolute; z-index: 2; top: 18%; left: calc(100% + 6px); padding: 8px 12px; border: 1px solid #d9d9d9; border-radius: 6px; background: var(--color-bg); color: var(--color-font); font-size: 12px; line-height: 1.7; white-space: nowrap; pointer-events: none; }
            .trend-months .to-left .trend-tip { left: auto; right: calc(100% + 6px); }
            .trend-months li:hover .trend-tip { display: block; }
            .trend-tip span { display: flex; align-items: center; gap: 6px; }
            .trend-tip em { margin-left: auto; padding-left: 14px; font-style: normal; font-weight: bold; }

            .trend-table { font-size: 13px; }
            .trend-table summary { cursor: pointer; }
            .trend-table table { width: 100%; margin-top: 8px; border-collapse: collapse; }
            .trend-table th, .trend-table td { padding: 4px 8px; border-bottom: 1px solid #e6e6e6; text-align: right; }
            .trend-table :is(th, td):first-child { text-align: left; }
        </style>
    @endpush
@endonce
<figure class="trend-chart">
    <figcaption>
        <b>{{ $chartTitle }}</b>
        @if ($chartNote !== null)
            <span class="trend-note">{{ $chartNote }}</span>
        @endif
    </figcaption>

    <ul class="trend-legend">
        @foreach ($lines as [$name, $color, $shape])
            <li><span class="trend-mark {{ $shape }}" style="--color: {{ $color }}"></span>{{ $name }}</li>
        @endforeach
    </ul>

    <div class="line-chart" style="--max: 100; --count: {{ $count }}; --y-grid: 5;" aria-hidden="true">
        <div class="lc-plot">
            <ul class="lc-y">
                @foreach ([0, 20, 40, 60, 80, 100] as $tick)
                    <li style="--t: {{ $tick }}">{{ $tick }}%</li>
                @endforeach
            </ul>

            <ul class="lc-x">
                @foreach ($labels as $i => $label)
                    <li style="--i: {{ $i }}">{{ $label }}</li>
                @endforeach
            </ul>

            @if ($nowIndex !== false)
                <div class="trend-now" style="--i: {{ $nowIndex }}"><span>現時点</span></div>
            @endif

            @foreach ($lines as $key => [$name, $color, $shape])
                {{-- --pi・--pv … 1つ前に打った点の位置と値（最初の点は自分と同じ） --}}
                @php $previous = null; @endphp
                <ul class="lc-series {{ $shape }}" style="--color: {{ $color }}">
                    @foreach ($trend[$key] as $i => $point)
                        @continue($point['rate'] === null)
                        <li style="--i: {{ $i }}; --v: {{ $point['rate'] }}; --pi: {{ $previous['i'] ?? $i }}; --pv: {{ $previous['rate'] ?? $point['rate'] }}"></li>
                        @php $previous = ['i' => $i, 'rate' => $point['rate']]; @endphp
                    @endforeach
                </ul>
            @endforeach

            {{-- 月に合わせると、その月の4つの割合を出す --}}
            <ul class="trend-months">
                @foreach ($labels as $i => $label)
                    @continue($trend['excused'][$i]['rate'] === null)
                    <li class="{{ $i > $count / 2 ? 'to-left' : '' }}" style="--i: {{ $i }}">
                        <div class="trend-tip">
                            <b>{{ $label }}</b>
                            @foreach ($lines as $key => [$name, $color, $shape])
                                <span><i class="trend-mark {{ $shape }}" style="--color: {{ $color }}"></i>{{ $name }}<em>{{ $percent($trend[$key][$i]['rate']) }}</em></span>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>

    <details class="trend-table">
        <summary>数字を表で見る</summary>
        <table>
            <thead>
                <tr>
                    <th>月</th>
                    @foreach ($lines as [$name])
                        <th>{{ $name }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($labels as $i => $label)
                    @continue($trend['excused'][$i]['rate'] === null)
                    <tr>
                        <td>{{ $label }}</td>
                        @foreach (array_keys($lines) as $key)
                            <td>{{ $percent($trend[$key][$i]['rate']) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </details>
</figure>
