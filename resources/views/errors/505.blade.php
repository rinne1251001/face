@extends('layouts.error')
@section('title', '505')

@section('content')
    <main>
        @include('errors.partials.game', [
            'code' => '505',
            'message' => 'サーバーが混み合っているか、メンテナンス中です。少し待ってから、もう一度お試しください。',
        ])
    </main>
@endsection
