@extends('layouts.app')
@section('title', 'アクセスエラー')
@push('styles')
@endpush
@section('content')

    <main>
        <p>403 | Forbidden</p>
        <p>{{ $exception->getMessage() }}</p>
    </main>

@endsection
@push('scripts')
@endpush