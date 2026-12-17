@extends('layouts.app')
@section('title', $teacher->name . ' - 教師詳細')
@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $teacher->name }}</h1>
                <div>
                    <a class="btn" href="{{ route('admin.teachers.edit', $teacher) }}">編集</a>

                    <form action="{{ route('admin.teachers.destroy', $teacher) }}" method="POST" style="display: inline;">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger" onclick="return confirm('本当に削除しますか？')">削除</button>
                    </form>

                    <a class="btn" href="{{ route('admin.teachers.index') }}">← 教師一覧に戻る</a>
                </div>
            </div>
            <div class="table-container">
                <table border="1">
                    <tr>
                        <th>教師名</th>
                        <td>{{ $teacher->name }}</td>
                    </tr>
                    <tr>
                        <th>ログインID</th>
                        <td>{{ $teacher->login_id ?? '未設定' }}</td>
                    </tr>
                    <tr>
                        <th>受け持ちクラス</th>
                        <td>
                            {{ $teacher->schoolClasses->isNotEmpty()
                                ? $teacher->schoolClasses->pluck('name')->implode('、')
                                : 'なし' }}
                        </td>
                    </tr>
                    <tr>
                        <th>担当授業</th>
                        <td>
                            @forelse ($teacher->subjects as $subject)
                                <div>{{ $subject->name }}（{{ $subject->schedule_label }}）</div>
                            @empty
                                未設定
                            @endforelse
                        </td>
                    </tr>
                </table>
            </div>

            <hr>

            <div id="calendar">
                @include('partials.week-calendar', [
                    'anchor' => 'calendar',
                    'weekUrl' => fn (string $date): string => route('admin.teachers.show', [$teacher, 'date' => $date]),
                    'subjectUrl' => fn (int $id): string => route('admin.subjects.show', $id),
                    'weekFormat' => 'Y年n月j日',
                ])
            </div>
        </div>
    </main>
@endsection