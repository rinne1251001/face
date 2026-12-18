@extends('layouts.app')

@section('title', $department->name . ' - 学科詳細')

@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $department->name }}</h1>
                <div>
                    <a class="btn" href="{{ route('admin.departments.edit', $department) }}">編集</a>

                        <form action="{{ route('admin.departments.destroy', $department) }}" method="POST" style="display: inline;">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-danger" onclick="return confirm('本当に削除しますか？')">削除</button>
                        </form>

                    <a class="btn" href="{{ route('admin.departments.index') }}">← 学科一覧に戻る</a>
                </div>
            </div>
            <div class="table-container">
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
                        <th>生徒数（{{ $year?->label ?? '今年度' }}）</th>
                        <td>{{ $department->students_count }}名</td>
                    </tr>
                </table>
            </div>
        </div>
    </main>
@endsection