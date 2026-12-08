@extends('layouts.app')
@section('title', '学科')
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>学科</h1>
            <a class="btn" href="{{ route('admin.departments.create') }}">＋ 学科を追加</a>
        </div>

        {{-- data-ajax-list：この中の見出し（data-ajax が付いたリンク）を押すと、リロードせずにここだけ入れ替わる --}}
        <div data-ajax-list>
            @include('admin.departments.partials.list')
        </div>
    </div>
</main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush