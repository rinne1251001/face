@extends('layouts.app')
@section('title', 'そっくり一覧')
@push('styles')
    <style>
        .table-container th {
            white-space: nowrap; /* 見出しを1文字ずつ折り返さない */
        }
        .face-thumb {
            width: 50px;
            height: 50px;
            object-fit: cover; /* 縦横の比が違う写真も、つぶさずに切り取って並べる */
            background-color: var(--color-sub);
            display: block;
        }
        .small {
            color: var(--color-font-light);
            font-size: 0.8em;
        }
        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            margin-top: 20px;
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>そっくり一覧</h1>
        </div>

        <p class="small">
            照合で、いちばん近かった生徒と2番目に近かった生徒の差（margin）が {{ $margin }} より小さく、本人と認められなかった照合です。
            @if ($all)
                類似度が低いもの（だれにも似ていない顔）も出しています。
            @else
                いちばん近かった生徒との類似度が {{ $threshold }} 以上のもの（そっくりな生徒がいる照合）だけを出しています。
            @endif
            同じ生徒が何度も出てくるときは、顔写真の撮り直しや追加を検討してください。
        </p>
        <p>
            {{ $logs->total() }}件（{{ $studentsCount }}人）
            @if ($all)
                <a class="btn-action" href="{{ route('admin.faces.lookalikes') }}">類似度が {{ $threshold }} 以上のものだけ出す</a>
            @else
                <a class="btn-action" href="{{ route('admin.faces.lookalikes', ['all' => 1]) }}">類似度が低いものも出す</a>
            @endif
        </p>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>名前</th>
                        <th>顔写真</th>
                        <th>margin</th>
                        <th>近かった回数（何回目か）</th>
                        <th>照合日時</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        @php($sample = $log->student->faceSamples->first())
                        <tr>
                            <td>
                                {{-- いちばん近かった生徒 --}}
                                <a href="{{ route('admin.students.show', $log->student) }}">{{ $log->student->name }}</a>
                                <br><span class="small">{{ $log->student->student_number }}</span>
                            </td>
                            <td>
                                @if ($sample)
                                    {{-- 押すと、写真の追加・削除の画面へ --}}
                                    <a href="{{ route('admin.faces.create', $log->student) }}" title="顔写真の追加・削除（登録 {{ $log->student->faceSamples->count() }}枚）">
                                        <img class="face-thumb" src="{{ route('admin.faces.image', $sample) }}" alt="{{ $log->student->name }}の顔写真" loading="lazy">
                                    </a>
                                @else
                                    <a class="small" href="{{ route('admin.faces.create', $log->student) }}">写真なし</a>
                                @endif
                            </td>
                            <td>
                                {{ number_format($log->margin, 3) }}
                                <br><span class="small">類似度 {{ number_format($log->similarity, 3) }}</span>
                            </td>
                            <td>
                                {{ $nth[$log->id] }}回目
                                <span class="small">（全{{ $totals[$log->student_id] }}回）</span>
                            </td>
                            <td>
                                {{ $log->created_at->format('Y/n/j H:i') }}
                                {{-- だれの照合か（先生の受付か、管理者の照合テストか） --}}
                                <br><span class="small">{{ $log->teacher ? "{$log->teacher->name}先生の受付" : '照合テスト' }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5">margin が {{ $margin }} より小さかった照合はありません。</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- ページ送り（30件ずつ） --}}
        @if ($logs->lastPage() > 1)
            <div class="pagination">
                @if ($logs->previousPageUrl())<a href="{{ $logs->previousPageUrl() }}" class="page-link">&laquo; 前へ</a>@endif
                <span class="page-link active">{{ $logs->currentPage() }} / {{ $logs->lastPage() }}</span>
                @if ($logs->nextPageUrl())<a href="{{ $logs->nextPageUrl() }}" class="page-link">次へ &raquo;</a>@endif
            </div>
        @endif

    </div>
</main>
@endsection