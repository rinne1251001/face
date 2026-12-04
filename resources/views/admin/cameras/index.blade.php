@extends('layouts.app')
@section('title', 'カメラ一覧')
@section('content')

    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>カメラ一覧</h1>
                <a class="btn" href="{{ route('admin.cameras.create') }}">カメラを追加</a>
            </div>

            <p>{{ $cameras->count() }}件</p>
            <div class="table-container">
                <table>
                    <thead>
                        <tr><th>教室</th><th>ログインID</th><th>ログイン可否</th><th>編集</th></tr>
                    </thead>
                    <tbody>
                        @foreach($cameras as $camera)
                            <tr>
                                <td>
                                    <a href="{{ route('admin.cameras.show', $camera) }}">
                                        {{ $camera->classroom->name }}
                                    </a>
                                </td>
                                <td>{{ $camera->login_id }}</td>
                                <td>{{ $camera->can_login ? 'ログイン可' : 'ログイン不可' }}</td>
                                <td><a class="btn-action" href="{{ route('admin.cameras.edit', $camera) }}">編集</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

        </div>
    </main>
@endsection