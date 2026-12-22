@extends('layouts.app')
@section('title', $card->idm ?? '入校証')
@section('content')

    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>入校証（{{ $card->idm ?? '読み取れません' }}）</h1>
                <div>
                    {{-- 入校証の画面なので、入校証の編集・削除・一覧へ（以前は教師の画面のリンクのままで、$teacher がなく 500 になっていた） --}}
                    <a class="btn" href="{{ route('admin.cards.edit', $card) }}">編集</a>

                        <form action="{{ route('admin.cards.destroy', $card) }}" method="POST" style="display: inline;">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-danger" data-confirm-message="本当に削除しますか？">削除</button>
                        </form>

                    <a class="btn" href="{{ route('admin.cards.index') }}">← 入校証一覧に戻る</a>
                </div>
            </div>

            <div class="table-container">
                <table border="1">
                    <tr>
                        <th>IDm</th>
                        <td>{{ $card->idm ?? '読み取れません' }}</td>
                    </tr>
                    <tr>
                        <th>生徒</th>
                        <td>{{ $card->student->name ?? '持ち主なし' }}</td>
                    </tr>
                    <tr>
                        <th>状態</th>
                        <td>{{ $card->is_active ? '有効' : '停止中' }}</td>
                    </tr>
                </table>
            </div>

        </div>
    <main>

@endsection