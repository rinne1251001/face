@extends('layouts.app')
@section('title', '403')

@section('content')
    <main>
        @include('errors.partials.game', [
            'code' => '403',
            'message' => $exception->getMessage() ?: 'このページを見る権限がありません',
        ])
    </main>
@endsection
