@extends('layouts.app')
@section('title', '顔写真一覧')
@push('styles')
    <style>
        .sample-container {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
        }
        .sample-container img {
            width: 50px;
            height: 50px;
            object-fit: cover;
            background-color: var(--color-sub);
            border: 2px solid transparent;
            display: block;
        }
        /* ほかの写真とあまり似ていない写真（照合で失敗しやすい。撮り直しや削除の目安） */
        .sample-container img.weak {
            border-color: var(--color-accent);
        }
        /* 古いモデルの写真（照合に使われない） */
        .sample-container img.old {
            opacity: 0.4;
        }
        .small {
            color: var(--color-font);
            font-size: 0.8em;
        }
        /* 登録品質の目安の色 */
        .quality-good { color: var(--color-main); }
        .quality-poor { color: var(--color-accent); }
        /* 照合の対象外（停止中）の生徒 */
        .inactive td {
            color: var(--color-font-light);
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>顔写真一覧</h1>
        </div>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>名前</th>
                        <th>顔写真</th>
                        <th>登録品質</th>
                        <th>特徴量</th>
                        <th>成功率</th>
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
                        <tr><td colspan="5">生徒が登録されていません。</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- ページ送り（20人ずつ） --}}
        <div>
            @if ($students->previousPageUrl())<a href="{{ $students->previousPageUrl() }}" class="page-link">前へ</a>@endif
            <span>{{ $students->currentPage() }} / {{ $students->lastPage() }}</span>
            @if ($students->nextPageUrl())<a href="{{ $students->nextPageUrl() }}" class="page-link">次へ</a>@endif
        </div>

    </div>
</main>
@endsection