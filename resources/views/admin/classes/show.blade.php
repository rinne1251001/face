@extends('layouts.app')
@section('title', 'クラス詳細')

@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>クラス詳細</h1>
        </div>
         <table border="1">
            <tr>
                <th>年度</th>
                <td>{{ $schoolClass->academicYear->label }}</td>
            </tr>
            <tr>
                <th>クラス名</th>
                <td>{{ $schoolClass->name }}</td>
            </tr>
            <tr>
                <th>学年</th>
                <td>{{ $schoolClass->grade }}</td>
            </tr>
            <tr>
                <th>教室</th>
                <td>{{ $schoolClass->classroom ? $schoolClass->classroom->name : '未設定' }}</td>
            </tr>
            <tr>
                <th>担任</th>
                <td>{{ $schoolClass->teachers->pluck('name')->join(', ') }}</td>
            </tr>
            <tr>
                <th>人数</th>
                <td>{{ $schoolClass->students_count }}</td>
            </tr>
        </table>


    </div>
</main>
@endsection