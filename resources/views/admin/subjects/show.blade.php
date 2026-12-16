@extends('layouts.app')
@section('title', $subject->name . ' - 授業詳細')
@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $subject->name }}（{{ $subject->academicYear?->year }}年度）</h1>
                <div>
                        <a class="btn" href="{{ route('admin.subjects.edit', $subject) }}">編集</a>

                            <form action="{{ route('admin.subjects.destroy', $subject) }}" method="POST" style="display: inline;">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-danger" onclick="return confirm('本当に削除しますか？')">削除</button>
                            </form>

                        <a class="btn" href="{{ route('admin.subjects.index', ['year' => $subject->academicYear?->year]) }}">← 授業一覧に戻る</a>
                    </div>
                </div>
            <div class="table-container">
                <table>
                    <tr>
                        <th>年度</th>
                        <td>{{ $subject->academicYear?->year }}年度</td>
                    </tr>
                    <tr>
                        <th>授業名</th>
                        <td>{{ $subject->name }}</td>
                    </tr>
                    <tr>
                        <th>学年</th>
                        <td>{{ $subject->grade }}年</td>
                    </tr>
                    <tr>
                        <th>担当教師</th>
                        <td>
                            @forelse ($subject->teachers as $teacher)
                                {{ $teacher->name }}@if (! $loop->last)、@endif
                            @empty
                                未設定
                            @endforelse
                        </td>
                    </tr>
                    <tr>
                        <th>生徒数</th>
                        <td>{{ $subject->students_count ?? $subject->students->count() }}人</td>
                    </tr>
                    <tr>
                        <th>期間</th>
                        <td>{{ $subject->start_date?->format('Y年n月j日') }} - {{ $subject->end_date?->format('Y年n月j日') }}</td>
                    </tr>
                </table>
            </div>
        </div>
    </main>
@endsection