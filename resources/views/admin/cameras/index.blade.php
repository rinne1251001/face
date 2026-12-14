@extends('layouts.app')
@section('title', 'カメラ一覧')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
@endpush
@section('content')

    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>カメラ一覧</h1>
                <a class="btn" href="{{ route('admin.cameras.create') }}">カメラを追加</a>
            </div>

            <div class="index-container">
                {{-- 検索フォーム。GET で送るので、検索した状態の URL をブックマーク・共有できる --}}
                <form class="search-container" method="GET" action="{{ route('admin.cameras.index') }}" role="search">
                    <div class="search-row">
                        <input type="search" name="q" value="{{ $q }}" placeholder="教室名・ログインIDで検索..." aria-label="カメラを検索">
                        <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                    </div>
                    <div class="filter-selects">
                        {{-- 選んだら、ボタンを押さなくてもすぐに絞り込む。階の選択肢は、カメラがある教室の階だけ --}}
                        <select name="floor" aria-label="階で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="階"><selectedcontent></selectedcontent></button>
                            <option value="">すべての階</option>
                            @foreach ($floors as $value => $label)
                                <option value="{{ $value }}" @selected($floor === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <select name="login" aria-label="ログインできるかで絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="ログイン可否"><selectedcontent></selectedcontent></button>
                            <option value="">ログイン可・不可</option>
                            @foreach ($loginFilters as $value => $label)
                                <option value="{{ $value }}" @selected($login === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- 検索しても、いまの並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    {{-- 絞り込んでいるときだけ出す --}}
                    @if ($filtering)
                        <a class="clear-link" href="{{ route('admin.cameras.index') }}">クリア</a>
                    @endif
                </form>

                {{-- data-ajax-list：この中の見出し（data-ajax が付いたリンク）を押すと、リロードせずにここだけ入れ替わる --}}
                <div data-ajax-list>
                    @include('admin.cameras.partials.list')
                </div>
            </div>

        </div>
    </main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush