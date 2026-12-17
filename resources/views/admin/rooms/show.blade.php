@extends('layouts.app')
@section('title', $room->name)
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $room->name }}</h1>
            <div>
                <a class="btn" href="{{ route('admin.rooms.edit', $room) }}">編集</a>

                    <form action="{{ route('admin.rooms.destroy', $room) }}" method="POST" style="display: inline;">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger" onclick="return confirm('本当に削除しますか？')">削除</button>
                    </form>

                <a class="btn" href="{{ route('admin.rooms.index') }}">← 教室一覧に戻る</a>
            </div>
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

        <hr>

        <div id="calendar">
            @include('partials.week-calendar', [
                'anchor' => 'calendar',
                'weekUrl' => fn (string $date): string => route('admin.rooms.show', [$room, 'date' => $date]),
                'subjectUrl' => fn (int $id): string => route('admin.subjects.show', $id),
                'weekFormat' => 'Y年n月j日',
            ])
        </div>
    </div>
</main>
@endsection