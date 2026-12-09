{{-- 顔写真一覧の表の部分。並び替え・ページ送りのときは、ここだけを Ajax で入れ替える --}}
<p class="table-cnt">全{{ $students->total() }}人</p>

<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの applySort() に渡している列のキー --}}
                @include('partials.sort-header', ['key' => 'name', 'label' => '名前'])
                <th>顔写真</th>
                {{-- 良い → ふつう → 要再登録 → 1枚だけ → 未登録 の順 --}}
                @include('partials.sort-header', ['key' => 'quality', 'label' => '登録品質'])
                {{-- 照合に使える（今のモデルの）写真の枚数の順 --}}
                @include('partials.sort-header', ['key' => 'samples', 'label' => '特徴量'])
                @include('partials.sort-header', ['key' => 'success', 'label' => '成功率'])
            </tr>
        </thead>
        <tbody>
            @forelse ($students as $student)
                @php($quality = $qualities[$student->id])
                @php($old = $student->faceSamples->where('model_version', '!=', $modelVersion)->count())
                <tr @class(['inactive' => ! $student->is_active])>
                    <td>
                        <a href="{{ route('admin.students.show', $student) }}">{{ $student->name }}</a>
                        <br><span class="small">{{ $student->student_number }}{{ $student->is_active ? '' : '（停止中・照合の対象外）' }}</span>
                    </td>
                    <td>
                        <div class="sample-container">
                            @foreach ($student->faceSamples as $sample)
                                @php($score = $quality['scores'][$sample->id] ?? null)
                                @if ($sample->image_path)
                                    {{-- 押すと、大きい写真を別のタブで開く --}}
                                    <a href="{{ route('admin.faces.image', $sample) }}" target="_blank" rel="noopener">
                                        <img src="{{ route('admin.faces.image', $sample) }}" alt="{{ $student->name }}の顔写真" loading="lazy"
                                             @class(['weak' => $score !== null && $score < $threshold, 'old' => $sample->model_version !== $modelVersion])
                                             title="{{ $sample->model_version !== $modelVersion ? '古いモデルの写真（照合に使われません）' : ($score !== null ? "ほかの写真との似ている度合い {$score}" : '登録 '.$sample->created_at->format('Y/n/j')) }}">
                                    </a>
                                @endif
                            @endforeach
                        </div>
                        <a class="small" href="{{ route('admin.faces.create', $student) }}">{{ $student->faceSamples->isEmpty() ? '登録する' : '追加・削除' }}</a>
                    </td>
                    <td>
                        <span @class(['quality-good' => $quality['level'] === 'good', 'quality-poor' => in_array($quality['level'], ['poor', 'none'], true)])>{{ $quality['label'] }}</span>
                    </td>
                    <td>
                        @if ($student->faceSamples->isEmpty())
                            －
                        @else
                            {{-- 次元の数（モデルで決まる。ふつうは全部同じ）と、照合に使える写真の数 --}}
                            {{ $student->faceSamples->pluck('dimension')->unique()->sort()->implode('・') }}次元
                            <br><span class="small">{{ $quality['usable'] }}件（{{ $modelVersion }}）</span>
                            @if ($old > 0)
                                <br><span class="small">古いモデル {{ $old }}件（照合に使われません）</span>
                            @endif
                        @endif
                    </td>
                    <td>
                        @if (isset($matchCounts[$student->id]) && $matchCounts[$student->id]['total'] > 0)
                            @php($count = $matchCounts[$student->id])
                            {{ round($count['accepted'] / $count['total'] * 100) }}%
                            <br><span class="small">{{ $count['accepted'] }}/{{ $count['total'] }}回</span>
                        @else
                            －<br><span class="small">記録なし</span>
                        @endif
                    </td>
                </tr>
            @empty
                {{-- 絞り込んで0件のときと、まだ1人もいないときで、文を変える --}}
                <tr><td colspan="5">{{ $filtering ? '条件に当てはまる生徒はいません。' : '生徒が登録されていません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $students])