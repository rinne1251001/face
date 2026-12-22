@extends('layouts.app')
@section('title', '入校証一覧')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
@endpush

@section('content')

    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>入校証一覧（{{ $year->label }}）</h1>
                <a class="btn" href="{{ route('admin.cards.create') }}">入校証追加</a>
            </div>

            <div class="index-container">
                <div class="search-wrapper">
                    <div class="year-container">
                        {{-- 年度の切り替え（?year= がなければ今年度。持ち主が選んだ年度に在籍している入校証と、持ち主のいない入校証を出す） --}}
                        @include('admin.partials.year-switch', ['year' => $year])
                    </div>

                    {{-- 検索フォーム。名前・学籍番号などが URL（アクセスログ・ブラウザの履歴）に残らないように、POST で送る
                         検索の文字はセッションに置き、一覧の URL にはキーだけを付ける（Admin\SearchController） --}}
                    <form class="search-container" method="POST" action="{{ route('admin.searches.store', 'cards') }}" role="search">
                        @csrf
                        <div class="search-row">
                            <input type="search" name="q" value="{{ $q }}" maxlength="{{ \App\Support\SearchTerms::MAX_LENGTH }}" placeholder="名前・学籍番号・IDm（16桁）で検索..." aria-label="入校証を検索">
                            <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                        </div>
                        <div class="filter-selects">
                            {{-- 学科・学年・クラス（持ち主の、選んだ年度の在籍で絞り込む） --}}
                            @include('admin.partials.enrollment-filters')
                            {{-- 生徒の選択肢は、学科・学年・クラスを選んでいたら、その生徒だけ（フリガナ順） --}}
                            <select name="student_id" aria-label="生徒で絞り込む" data-submit-on-change>
                                <button data-placeholder="生徒"><selectedcontent></selectedcontent></button>
                                <option value="">すべての生徒</option>
                                <option value="none" @selected($studentId === 'none')>持ち主なし</option>
                                @foreach ($students as $student)
                                    <option value="{{ $student->id }}" @selected($studentId === $student->id)>{{ $student->name }}（{{ $student->student_number }}）</option>
                                @endforeach
                            </select>
                            <select name="active" aria-label="有効かどうかで絞り込む" data-submit-on-change>
                                <button data-placeholder="有効かどうか"><selectedcontent></selectedcontent></button>
                                <option value="">有効・停止中</option>
                                @foreach ($activeFilters as $value => $label)
                                    <option value="{{ $value }}" @selected($active === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        {{-- 検索しても、いまの年度・並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                        <input type="hidden" name="year" value="{{ $year->year }}">
                        <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                        <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                        {{-- 絞り込んでいるときだけ出す（年度はそのまま） --}}
                        @if ($filtering)
                            <a class="clear-link" href="{{ route('admin.cards.index', ['year' => $year->year]) }}">クリア</a>
                        @endif
                    </form>
                </div>

                {{-- data-ajax-list：この中の data-ajax が付いたリンク（並び替え・ページ送り）を押すと、リロードせずにここだけ入れ替わる --}}
                <div data-ajax-list>
                    @include('admin.cards.partials.list')
                </div>
            </div>
        </div>
    </main>

@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush