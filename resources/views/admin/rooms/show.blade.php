@extends('layouts.app')

@section('title', $room->name . ' - 教室詳細')

@section('content')
    <main class="main">
        <div class="content-wrapper">
            <table>
                <tr>
                    <th>教室名</th>
                    <td>{{ $room->name }}</td>
                </tr>
                <tr>
                    <th>階</th>
                    <td>{{ $room->floor !== null ? $room->floor_label : '未設定' }}</td>
                </tr>
                <tr>
                    <th>クラス名</th>
                    <td>
                        {{ $room->schoolClasses->isNotEmpty()
                            ? $room->schoolClasses->pluck('name')->implode('、')
                            : '未定' }}
                    </td>
                </tr>
            </table>
        </div>
    </main>
@endsection