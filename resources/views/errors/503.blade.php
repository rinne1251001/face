@extends('layouts.error')
@section('title', '503')

@section('content')
    <main>
        @include('errors.partials.game', [
            'code' => '503',
            'message' => 'サーバーが混み合っているか、メンテナンス中です。少し待ってから、もう一度お試しください。',
        ])
    </main>
@endsection