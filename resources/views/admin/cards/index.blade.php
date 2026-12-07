@extends('layouts.app')
@section('title', '入校証一覧')

@section('content')

    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>入校証一覧</h1>
                <a class="btn" href="{{ route('admin.cards.create') }}">入校証追加</a>
            </div>
            <p>{{ $cards->count() }}件</p>

            <div class="table-container">
                <table>
                    <thead>
                        <tr><th>生徒の名前</th> <th>IDm</th> <th>有効かどうか</th> <th>操作</th></tr>
                    </thead>
                    <tbody>
                        @foreach($cards as $card)
                            <tr>
                                <td><a href="{{ route('admin.cards.show', $card) }}">{{ $card->student->name }}</a></td>
                                <td>{{ $card->idm }}</td>
                                <td>{{ $card->is_active }}</td>
                                <td>
                                    <a href="{{ route('admin.cards.edit', $card) }}">編集</a>
                                    <form method="POST" action="{{ route('admin.cards.destroy', $card) }}" style="display:inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" onclick="return confirm('本当に削除しますか？')">削除</button>
                                    </form>
                            </tr>
                        @endforeach
                      </tbody>
                </table>
            </div>

            {{-- ページ送り --}}
            @include('partials.pagination', ['paginator' => $cards])
        </div>
    </main>

@endsection