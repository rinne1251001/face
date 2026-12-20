@extends('layouts.app')
@section('title', '404')
@push('styles')
    <style nonce="{{ Vite::cspNonce() }}">

    </style>
@endpush

@section('content')

    <main>
        <p>404 | not found</p>
        <p>お探しのページは見つかりませんでした</p>
    </main>

@endsection
@push('scripts')
    <script nonce="{{ Vite::cspNonce() }}"></script>
@endpush