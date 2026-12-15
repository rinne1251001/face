@extends('layouts.app')
@section('title', 'カメラの詳細')
@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $classroom->name }}のカメラ</h1>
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
        </div>
    </main>

@endsection