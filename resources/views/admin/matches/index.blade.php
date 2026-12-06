@extends('layouts.app')
@section('title', '照合')
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>照合ログ一覧</h1>
        </div>

        {{-- 全部で何件か（表には50件ずつ出す） --}}
        <p>{{ $logs->total() }}件</p>

        <table>
            <thead>
                <tr>
                    <th>照合日時</th>
                    <th>生徒</th>
                    <th>結果</th>
                    <th>類似度</th>
                    <th>出席記録</th>
                    <th>照合者</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr>
                        {{-- 照合日時 --}}
                        <td>{{ $log->created_at->format('Y/m/d H:i:s') }}</td>

                        {{-- 最も近かった生徒（該当なし・削除済みは null） --}}
                        <td>
                            @if ($log->student)
                                {{ $log->student->name }}
                            @elseif ($log->student_id)
                                削除済み (ID: {{ $log->student_id }})
                            @else
                                該当なし
                            @endif
                        </td>

                        {{-- 結果（なりすましで断った照合は、照合していない） --}}
                        <td>{{ $log->spoof ? 'なりすまし疑い' : ($log->accepted ? '成功' : '失敗') }}</td>

                        {{-- 類似度（照合しなかったときは空） --}}
                        <td>{{ $log->similarity === null ? '-' : number_format($log->similarity * 100, 1).'%' }}</td>

                        {{-- この照合で記録した出席（attendanceリレーション） --}}
                        <td>{{ $log->attendance ? '記録あり' : '-' }}</td>

                        {{-- だれの照合か（先生の受付・教室のカメラ・管理者の照合テスト） --}}
                        <td>{{ $log->sourceLabel() }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">照合ログはまだありません。</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        {{-- ページ送り（50件ずつ） --}}
        @if ($logs->lastPage() > 1)
            <div>
                @if ($logs->previousPageUrl())<a href="{{ $logs->previousPageUrl() }}">前へ</a>@endif
                <span>{{ $logs->currentPage() }} / {{ $logs->lastPage() }}</span>
                @if ($logs->nextPageUrl())<a href="{{ $logs->nextPageUrl() }}">次へ</a>@endif
            </div>
        @endif
    </div>
</main>
@endsection