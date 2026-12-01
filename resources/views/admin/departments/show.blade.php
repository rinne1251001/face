@extends('layouts.app')

@section('title', $department->name . ' - 学科詳細')

@section('content')
    <main class="main">
        <div class="content-wrapper">
            <table>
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
                    <td>{{ $department->students_count ?? $department->students->count() }}名</td>
                </tr>
            </table>
        </div>
    </main>
@endsection