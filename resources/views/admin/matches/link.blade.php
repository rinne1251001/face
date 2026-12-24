@extends('layouts.app')
@section('title', '照合')
@push('styles')
    <style nonce="{{ Vite::cspNonce() }}">
        .link-wrapper {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            justify-content: center;
            margin-top: 40px;
        }
        .link {
            display: grid;
            justify-content: center;
            padding: 10px 20px;
            width: 10em;
            border: var(--color-main) 1px solid;
            color: var(--color-main);
        }
        .link:hover {
            display: grid;
            justify-content: center;
            padding: 10px 20px;
            width: 10em;
            border: var(--color-accent) 1px solid;
            color: var(--color-accent);
        }
        .link-wrapper h2 {
            font-weight: bold;
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>照合</h1>
        </div>

        <div class="link-wrapper">
            <a class="link" href="{{ route('admin.matches.index') }}">
                <h2>照合ログ一覧</h2>
            </a>

            <a class="link" href="{{ route('admin.faces.index') }}">
                <h2>顔写真一覧</h2>
            </a>

            <a class="link" href="{{ route('admin.faces.lookalikes') }}">
                <h2>そっくり一覧</h2>
            </a>

            <a class="link" href="{{ route('admin.cards.index') }}">
                <h2>入校証一覧</h2>
            </a>

            <a class="link" href="{{ route('admin.face.match.show') }}">
                <h2>顔認証テスト</h2>
            </a>

            <a class="link" href="{{ route('admin.cards.match.show') }}">
                <h2>入校証テスト</h2>
            </a>

            <a class="link" href="{{ route('admin.remote-links.index') }}">
                <h2>出席URLの回数制限</h2>
            </a>
        </div>
    </div>
</main>
@endsection