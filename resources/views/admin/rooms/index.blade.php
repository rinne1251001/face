@extends('layouts.app')
@section('title', '教室一覧')
@push('styles')
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
@endpush

@section('content')

    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>教室一覧</h1>
                <div>
                    <a class="btn" href="{{ route('admin.rooms.create') }}">教室追加</a>
                    <a class="btn" href="{{ route('admin.cameras.index') }}">カメラ確認</a>
                </div>
            </div>

            <div class="index-container">
                {{-- 検索フォーム。GET で送るので、検索した状態の URL をブックマーク・共有できる --}}
                <form class="search-container" method="GET" action="{{ route('admin.rooms.index') }}" role="search">
                    <div class="search-row">
                        <input type="search" name="q" value="{{ $q }}" placeholder="教室名・クラス名で検索" aria-label="教室を検索">
                        <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                    </div>
                    <div class="filter-selects">
                        {{-- 階を選んだら、ボタンを押さなくてもすぐに絞り込む --}}
                        <select name="floor" aria-label="階で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="階"><selectedcontent></selectedcontent></button>
                            <option value="">階</option>
                            @foreach ($floors as $f)
                                <option value="{{ $f->floor }}" @selected($floor === $f->floor)>{{ $f->floor_label }}</option>
                            @endforeach
                        </select>
                        {{-- 紐づくクラスのあり・なし（これも選んだらすぐ絞り込む） --}}
                        <select name="classes" aria-label="紐づくクラスで絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="クラス"><selectedcontent></selectedcontent></button>
                            <option value="">クラス</option>
                            <option value="with" @selected($classFilter === 'with')>クラスあり</option>
                            <option value="without" @selected($classFilter === 'without')>クラスなし</option>
                        </select>
                    </div>
                    {{-- 検索しても、いまの並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    @if ($filtering)
                        <a class="clear-link" href="{{ route('admin.rooms.index') }}">クリア</a>
                    @endif
                </form>

                {{-- data-ajax-list：この中の見出し（data-ajax が付いたリンク）を押すと、リロードせずにここだけ入れ替わる --}}
                <div data-ajax-list>
                    @include('admin.rooms.partials.list')
                </div>
            </div>
        </div>
    </main>

@endsection
@push('scripts')
    {{-- 並び替えをリロードなしで行う（生徒一覧と同じ ajax-list.js を使う） --}}
    @vite('resources/js/ajax-list.js')
@endpush