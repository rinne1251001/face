@extends('layouts.app')
@section('title', 'クラス一覧')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
@endpush
@section('content')

<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>クラス一覧（{{ $year->label }}）</h1>
            {{-- 読み取り専用の年度では、追加のボタンを出さない --}}
            @if ($year->isEditable())
                <a class="btn" href="{{ route('admin.classes.create', ['year' => $year->year]) }}">＋ クラスを追加</a>
            @endif
        </div>

        <div class="index-container">
            <div class="search-wrapper">
                <div class="year-container">
                    @include('admin.partials.year-switch', ['year' => $year])
                    @include('admin.partials.year-lock-notice', ['year' => $year])
                </div>

                {{-- 検索フォーム。GET で送るので、検索した状態の URL をブックマーク・共有できる --}}
                <form class="search-container" method="GET" action="{{ route('admin.classes.index') }}" role="search">
                    <div class="search-row">
                        <div class="search">
                            <input type="search" name="q" value="{{ $q }}" placeholder="クラス名・教師名で検索" aria-label="クラスを検索">
                            <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                        </div>
                        @if ($filtering)
                            <div class="clear">
                                {{-- 絞り込んでいるときだけ出す（年度はそのまま） --}}
                                <a class="clear-link" href="{{ route('admin.classes.index', ['year' => $year->year]) }}">クリア</a>
                            </div>
                        @endif
                    </div>
                    <div class="filter-selects">
                        {{-- 選んだら、ボタンを押さなくてもすぐに絞り込む --}}
                        <select name="students" aria-label="生徒数で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="生徒数"><selectedcontent></selectedcontent></button>
                            <option value="">生徒数</option>
                            @foreach ($studentRanges as $key => $range)
                                <option value="{{ $key }}" @selected($students === (string) $key)>{{ $range['label'] }}</option>
                            @endforeach
                        </select>
                        <select name="teachers" aria-label="受け持ちの教師で絞り込む" onchange="this.form.requestSubmit()">
                        <button data-placeholder="担任"><selectedcontent></selectedcontent></button>
                            <option value="">担任</option>
                            <option value="with" @selected($teachers === 'with')>担任あり</option>
                            <option value="without" @selected($teachers === 'without')>担任なし</option>
                        </select>
                    </div>
                    {{-- 検索しても、いまの並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    <input type="hidden" name="year" value="{{ $year->year }}">
                </form>
            </div>

            {{-- data-ajax-list：この中の見出し（data-ajax が付いたリンク）を押すと、リロードせずにここだけ入れ替わる --}}
            <div data-ajax-list>
                @include('admin.classes.partials.list')
            </div>
        </div>
    </div>
</main>
@endsection
@push('scripts')
    {{-- 並び替えをリロードなしで行う（生徒一覧・教室一覧と同じ ajax-list.js を使う） --}}
    @vite('resources/js/ajax-list.js')
@endpush