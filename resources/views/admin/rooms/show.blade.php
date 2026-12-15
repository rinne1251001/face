@extends('layouts.app')
@section('title', $room->name)
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $room->name }}</h1>
        </div>
        <div class="table-container">
            <table border="1">
                <tr>
                    <th>教室名</th>
                    <td>{{ $room->name }}</td>
                </tr>
                <tr>
                    <th>階</th>
                    <td>{{ $room->floor }}階</td>
                </tr>
                <tr>
                    <th>クラス名</th>
                    <td>
                        @if ($room->schoolClasses->isNotEmpty())
                            {{ $room->schoolClasses->pluck('name')->join(', ') }}
                        @else
                            紐づくクラスはありません
                        @endif
                    </td>
                </tr>
                <tr>
                    <th>カメラ</th>
                    <td>{{ $room->camera ? 'あり' : 'なし' }}</td>
                </tr>
            </table>
        </div>
    </div>
</main>
@endsection