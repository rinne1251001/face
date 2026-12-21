@extends('layouts.app')
@section('title', '404')

@section('content')
    <main>
        @include('errors.partials.game', [
            'code' => '404',
            'message' => 'お探しのページは見つかりませんでした',
        ])
    </main>
@endsection
