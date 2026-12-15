@extends('layouts.app')
@section('title', $teacher->name . ' - 教師詳細')
@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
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
        </div>
    </main>
@endsection