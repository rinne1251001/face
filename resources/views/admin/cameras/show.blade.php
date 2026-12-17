@extends('layouts.app')
@section('title', 'カメラの詳細')
@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $classroom->name }}のカメラ</h1>
               <div>
                    <a class="btn" href="{{ route('admin.cameras.edit', $camera) }}">編集</a>
                    <form action="{{ route('admin.cameras.destroy', $camera) }}" method="POST" style="display: inline;">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger" onclick="return confirm('本当に削除しますか？')">削除</button>
                    </form>
                </div>
            </div>

            <div class="table-container">
                <table border="1">
                    <tr>
                        <th>ログインID</th>
                        <td>{{ $camera->login_id }}</td>
                    </tr>
                    <tr>
                        <th>教室名</th>
                        <td>{{ $classroom->name }}</td>
                    </tr>
                    <tr>
                        <th>ログイン</th>
                        <td>{{ $camera->can_login ? '可' : '不可' }}</td>
                    </tr>
                </table>
            </div>

            <hr>

            <div id="calendar">
                @include('partials.week-calendar', [
                    'anchor' => 'calendar',
                    'weekUrl' => fn (string $date): string => route('admin.cameras.show', [$camera, 'date' => $date]),
                    'subjectUrl' => fn (int $id): string => route('admin.subjects.show', $id),
                    'weekFormat' => 'Y年n月j日',
                ])
            </div>
        </div>
    </main>

@endsection