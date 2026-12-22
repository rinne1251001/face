@extends('layouts.app')
@section('title', '顔写真一覧')
@push('styles')
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
    <style nonce="{{ Vite::cspNonce() }}">
        .sample-container {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
        }
        .sample-container img {
            width: 50px;
            height: 50px;
            object-fit: cover;
            background-color: var(--color-sub);
            border: 2px solid transparent;
            display: block;
        }
        /* ほかの写真とあまり似ていない写真（照合で失敗しやすい。撮り直しや削除の目安） */
        .sample-container img.weak {
            border-color: var(--color-accent);
        }
        /* 古いモデルの写真（照合に使われない） */
        .sample-container img.old {
            opacity: 0.4;
        }
        .small {
            color: var(--color-font);
            font-size: 0.8em;
        }
        /* 登録品質の目安の色 */
        .quality-good { color: var(--color-main); }
        .quality-poor { color: var(--color-accent); }
        /* 照合の対象外（停止中）の生徒 */
        .inactive td {
            color: var(--color-font-light);
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>顔写真一覧（{{ $year->label }}）</h1>
        </div>

        <div class="index-container">
            <div class="search-wrapper">
                <div class="year-container">
                    {{-- 年度の切り替え（?year= がなければ今年度。選んだ年度に在籍している生徒の分だけ出す） --}}
                    @include('admin.partials.year-switch', ['year' => $year])
                </div>

                {{-- 検索フォーム。名前・学籍番号などが URL（アクセスログ・ブラウザの履歴）に残らないように、POST で送る
                     検索の文字はセッションに置き、一覧の URL にはキーだけを付ける（Admin\SearchController） --}}
                <form class="search-container" method="POST" action="{{ route('admin.searches.store', 'faces') }}" role="search">
                    @csrf
                    <div class="search-row">
                        <input type="search" name="q" value="{{ $q }}" maxlength="{{ \App\Support\SearchTerms::MAX_LENGTH }}" placeholder="名前・学籍番号で検索..." aria-label="生徒を検索">
                        <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                    </div>
                    <div class="filter-selects">
                        {{-- 学科・学年・クラス（選んだ年度の在籍で絞り込む） --}}
                        @include('admin.partials.enrollment-filters')
                        {{-- 登録品質（表の「登録品質」と同じ判定） --}}
                        <select name="quality" aria-label="登録品質で絞り込む" data-submit-on-change>
                            <button data-placeholder="登録品質"><selectedcontent></selectedcontent></button>
                            <option value="">すべての登録品質</option>
                            @foreach ($qualityFilters as $value => $label)
                                <option value="{{ $value }}" @selected($quality === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        {{-- 成功率（その生徒が「いちばん近い」と判定された照合のうち、本人と認められた割合） --}}
                        <select name="success" aria-label="成功率で絞り込む" data-submit-on-change>
                            <button data-placeholder="成功率"><selectedcontent></selectedcontent></button>
                            <option value="">すべての成功率</option>
                            @foreach ($successRanges as $value => $range)
                                <option value="{{ $value }}" @selected($success === $value)>{{ $range['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- 検索しても、いまの年度・並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="year" value="{{ $year->year }}">
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    {{-- 絞り込んでいるときだけ出す（年度はそのまま） --}}
                    @if ($filtering)
                        <a class="clear-link" href="{{ route('admin.faces.index', ['year' => $year->year]) }}">クリア</a>
                    @endif
                </form>
            </div>

            {{-- data-ajax-list：この中の data-ajax が付いたリンク（並び替え・ページ送り）を押すと、リロードせずにここだけ入れ替わる --}}
            <div data-ajax-list>
                @include('admin.faces.partials.list')
            </div>
        </div>

    </div>
</main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush