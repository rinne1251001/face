@extends('layouts.app')

@section('title', $department->name . ' - 学科詳細')

@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $department->name }}</h1>
            </div>
            <div class="table-contaner">
                <table border="1">
                    <tr>
                        <th>学科名</th>
                        <td>{{ $department->name }}</td>
                    </tr>
                    <tr>
                        <th>修業年限</th>
                        <td>{{ $department->years ? $department->years . '年' : '未設定' }}</td>
                    </tr>
                    <tr>
                        <th>生徒数</th>
                        <td>{{ $department->students_count }}名</td>
                    </tr>
                </table>
            </div>
        </div>
    </main>
@endsection