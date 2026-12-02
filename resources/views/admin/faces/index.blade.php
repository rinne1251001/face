@extends('layouts.app')
@section('title', '顔写真一覧')
@push('styles')
    <style>
        .sample-container {
            display: flex;
            gap: 5px;
        }
        .sample-container img {
            width: 50px;
            height: 50px;
            background-color: var(--color-sub);
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>顔写真一覧</h1>
        </div>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>名前</th>
                        <th>顔写真</th>
                        <th>登録品質</th>
                        <th>特徴量</th>
                        <th>成功率</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($students as $student)
                        <tr>
                            <td><a href="{{ route('admin.students.show', $student) }}">{{ $student->name }}</a></td>
                            <td>
                                <div class="sample-container">
                                    <img src="a">
                                    <img src="a">
                                    <img src="a">
                                    <img src="a">
                                    <img src="a">
                                </div>
                            </td>
                            <td></td>
                            <td></td>
                            <th></th>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

    </div>
</main>
@endsection