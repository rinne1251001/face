@extends('layouts.app')
@section('title', '照合')
@push('styles')
    <style>
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>照合ログ一覧</h1>
        </div>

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

                        {{-- 結果（castsでboolean化されているためそのまま判定可能） --}}
                        <td>{{ $log->accepted ? '成功' : '失敗' }}</td>

                        {{-- 類似度 --}}
                        <td>{{ number_format($log->similarity * 100, 1) }}%</td>

                        {{-- この照合で記録した出席（attendanceリレーション） --}}
                        <td>{{ $log->attendance ? '記録あり' : '-' }}</td>

                        {{-- 照合した教師（null の場合は管理者の照合テスト） --}}
                        <td>{{ $log->teacher->name ?? '管理者テスト' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">照合ログはまだありません。</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</main>
@endsection