@extends('layouts.app')
@section('title', 'そっくり一覧')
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
        /* 写真の下の「①」「②」 */
        .sample-container figure {
            margin: 0;
            text-align: center;
        }
        .small {
            color: var(--color-main);
            font-size: 0.8em;
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>そっくり一覧（{{ $year->label }}）</h1>
        </div>

        <div class="index-container">
            <div class="search-wrapper">
                <div class="year-container">
                    {{-- 年度の切り替え（?year= がなければ今年度。選んだ年度の期間に照合した記録だけ出す。照合ログの一覧と同じ） --}}
                    @include('admin.partials.year-switch', ['year' => $year])
                </div>

                {{-- 検索フォーム。名前・学籍番号などが URL（アクセスログ・ブラウザの履歴）に残らないように、POST で送る
                     検索の文字はセッションに置き、一覧の URL にはキーだけを付ける（Admin\SearchController） --}}
                <form class="search-container" method="POST" action="{{ route('admin.searches.store', 'lookalikes') }}" role="search">
                    @csrf
                    <div class="search-row">
                        <input type="search" name="q" value="{{ $q }}" maxlength="{{ \App\Support\SearchTerms::MAX_LENGTH }}" placeholder="①・②の名前・学籍番号で検索..." aria-label="照合した生徒を検索">
                        <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                    </div>
                    <div class="filter-selects">
                        {{-- 選ぶと、すぐにその条件で表示し直す（選択肢ごとに、件数と人数を出す。この件数は絞り込みに関係なく全部の数） --}}
                        {{-- wide：選択肢の文が長いので、2列並ぶ幅のときは2列分使う（1列のときは1列のまま。app.css） --}}
                        <select class="wide" name="similarity" aria-label="表示する照合" data-submit-on-change>
                            <button data-placeholder="類似度"><selectedcontent></selectedcontent></button>
                            {{-- value を空にすると、はじめて開いたとき（指定なし＝類似度が高い照合）と見分けられないので all にする --}}
                            <option value="all" @selected($similarity === 'all')>すべての照合（類似度が高い・低いの両方）</option>
                            <option value="high" @selected($similarity === 'high')>類似度が{{ $threshold }}以上（そっくりな生徒がいる照合）</option>
                            <option value="low" @selected($similarity === 'low')>類似度が{{ $threshold }}より低い（だれにも似ていない顔・margin に関係なくすべて）</option>
                        </select>
                        {{-- 学科・学年・クラス（①か②の、選んだ年度の在籍で絞り込む） --}}
                        @include('admin.partials.enrollment-filters')
                        {{-- 名前：①か②がその生徒（選択肢は、この一覧に出てくる生徒だけ。フリガナ順） --}}
                        <select name="student_id" aria-label="生徒で絞り込む" data-submit-on-change>
                            <button data-placeholder="名前"><selectedcontent></selectedcontent></button>
                            <option value="">すべての生徒</option>
                            @foreach ($students as $student)
                                <option value="{{ $student->id }}" @selected($studentId === $student->id)>{{ $student->name }}（{{ $student->student_number }}）</option>
                            @endforeach
                        </select>
                        {{-- 回数：同じ2人の組み合わせが、この一覧に全部で何回出ているか --}}
                        <select name="count" aria-label="回数で絞り込む" data-submit-on-change>
                            <button data-placeholder="回数"><selectedcontent></selectedcontent></button>
                            <option value="">すべての回数</option>
                            @foreach ($pairCountRanges as $value => $range)
                                <option value="{{ $value }}" @selected($pairCount === (string) $value)>{{ $range['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- 検索しても、いまの年度・並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="year" value="{{ $year->year }}">
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    {{-- 絞り込んでいるときだけ出す（年度と、high・low・all の選択はそのまま） --}}
                    @if ($filtering)
                        <a class="clear-link" href="{{ route('admin.faces.lookalikes', ['year' => $year->year, 'similarity' => $similarity]) }}">クリア</a>
                    @endif
                </form>
            </div>

            {{-- data-ajax-list：この中の data-ajax が付いたリンク（並び替え・ページ送り）を押すと、リロードせずにここだけ入れ替わる --}}
            <div data-ajax-list>
                @include('admin.faces.partials.lookalikes-list')
            </div>
        </div>

    </div>
</main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush