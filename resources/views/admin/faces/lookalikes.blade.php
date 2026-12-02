@extends('layouts.app')
@section('title', 'そっくり一覧')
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
        /* 写真の下の「①」「②」 */
        .sample-container figure {
            margin: 0;
            text-align: center;
        }
        .small {
            color: var(--color-main);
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

        {{-- 選ぶと、すぐにその条件で表示し直す（選択肢ごとに、件数と人数を出す） --}}
        <form method="GET" action="{{ route('admin.faces.lookalikes') }}">
            <select name="similarity" aria-label="表示する照合" onchange="this.form.submit()">
                <option value="high" @selected($similarity === 'high')>類似度が{{ $threshold }}以上（そっくりな生徒がいる照合）：{{ $counts['high']['logs'] }}件（{{ $counts['high']['students'] }}人）</option>
                <option value="low" @selected($similarity === 'low')>類似度が{{ $threshold }}より低い（だれにも似ていない顔・margin に関係なくすべて）：{{ $counts['low']['logs'] }}件（{{ $counts['low']['students'] }}人）</option>
            </select>
            <noscript><button class="btn">表示</button></noscript>
        </form>

        <div>
            {{-- 選んでいるほうの件数と人数 --}}
            {{ $counts[$similarity]['logs'] }}件（{{ $counts[$similarity]['students'] }}人）
            @if ($similarity === 'high')
                <span class="small">①との類似度は {{ $threshold }} 以上なのに、①と②の類似度の差（margin）が {{ $margin }} より小さく、本人と認められなかった照合</span>
            @else
                <span class="small">いちばん近かった生徒（①）との類似度も {{ $threshold }} より低く、本人と認められなかった照合（margin に関係なく、すべて）</span>
            @endif
        </div>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>名前①</th>
                        <th>名前②</th>
                        <th>顔写真</th>
                        <th>margin</th>
                        <th>回数</th>
                        <th>照合日時</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr>
                            <td>
                                {{-- いちばん近かった生徒 --}}
                                <a href="{{ route('admin.students.show', $log->student) }}">{{ $log->student->name }}</a>
                                <br><span class="small">{{ $log->student->student_number }}</span>
                            </td>
                            <td>
                                {{-- 2番目に近かった生徒（①と間違われた生徒） --}}
                                @if ($log->secondStudent)
                                    <a href="{{ route('admin.students.show', $log->secondStudent) }}">{{ $log->secondStudent->name }}</a>
                                    <br><span class="small">{{ $log->secondStudent->student_number }}</span>
                                @else
                                    －<br><span class="small">記録なし</span>
                                @endif
                            </td>
                            <td>
                                {{-- ①と②の写真を並べる（押すと、その生徒の写真の追加・削除の画面へ） --}}
                                <div class="sample-container">
                                    @foreach (['①' => $log->student, '②' => $log->secondStudent] as $mark => $student)
                                        @continue($student === null)
                                        @php($sample = $student->faceSamples->first())
                                        <figure>
                                            <a href="{{ route('admin.faces.create', $student) }}" title="{{ $student->name }}の顔写真の追加・削除（登録 {{ $student->faceSamples->count() }}枚）">
                                                @if ($sample)
                                                    <img src="{{ route('admin.faces.image', $sample) }}" alt="{{ $student->name }}の顔写真" loading="lazy">
                                                @else
                                                    <span class="small">写真なし</span>
                                                @endif
                                            </a>
                                            <figcaption class="small">{{ $mark }}</figcaption>
                                        </figure>
                                    @endforeach
                                </div>
                            </td>
                            <td>
                                {{-- 2位がいない照合（顔の登録が1人だけ）は、margin がない --}}
                                {{ $log->margin === null ? '－' : number_format($log->margin, 3) }}
                                <br><span class="small">類似度 {{ number_format($log->similarity, 3) }}</span>
                            </td>
                            <td>
                                {{-- この2人の組み合わせが、何回目か（①と②が入れ替わっても同じ組み合わせ） --}}
                                {{ $nth[$log->id] }}回目
                            </td>
                            <td>
                                {{ $log->created_at->format('Y/n/j H:i') }}
                                {{-- だれの照合か（先生の受付か、管理者の照合テストか） --}}
                                <br><span class="small">{{ $log->teacher ? "{$log->teacher->name}先生の受付" : '照合テスト' }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">
                                {{ $similarity === 'high'
                                    ? "margin が {$margin} より小さかった照合はありません。"
                                    : "類似度が {$threshold} より低かった照合はありません。" }}
                            </td>
                        </tr>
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