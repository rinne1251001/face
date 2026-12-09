@extends('layouts.app')
@section('title', '授業一覧')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
<style>
    :root {
        /* ボーダー・ライン色 */
        --color-border-edit: #E0E4F3;
        --color-border-delete: #F0C5BF;

        /* 背景色（テーブル・バッジ・ボタン等） */
        --color-bg-edit: #EEF0F9;

        /* テキスト色（特定コンポーネント用） */
        --color-text-delete: #B85B50;
    }

    .subject-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        white-space: nowrap;
    }

    .subject-edit-button,
    .subject-delete-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 36px;
        padding: 8px 13px;
        border-radius: 7px;
        font-size: 12px;
        font-weight: 700;
        cursor: pointer;
        transition: opacity 0.2s;
    }

    .subject-edit-button {
        background: var(--color-bg-edit);
        color: var(--color-font);
        border: 1px solid var(--color-border-edit);
    }

    .subject-delete-button {
        background: var(--color-bg);
        color: var(--color-text-delete);
        border: 1px solid var(--color-border-delete);
    }

    .subject-edit-button:hover,
    .subject-delete-button:hover {
        opacity: 0.7;
    }
</style>
@endpush
@section('content')

<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>授業一覧（{{ $year->label }}）</h1>
            {{-- 読み取り専用の年度では、追加のボタンを出さない --}}
            @if ($year->isEditable())
                <div>
                    <a class="btn" href="{{ route('admin.subjects.create', ['year' => $year->year]) }}">＋ 授業を追加</a>
                </div>
            @endif
        </div>

        <div class="index-container">
            <div class="search-wrapper">
                <div class="year-container">
                    @include('admin.partials.year-switch', ['year' => $year])
                    @include('admin.partials.year-lock-notice', ['year' => $year])
                </div>
                {{-- 検索フォーム。GET で送るので、検索した状態の URL をブックマーク・共有できる --}}
                <form class="search-container" method="GET" action="{{ route('admin.subjects.index') }}" role="search">
                    <div class="search-row">
                        <input type="search" name="q" value="{{ $q }}" placeholder="授業名・教師名・クラスで検索" aria-label="授業を検索">
                        <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                    </div>
                    <div class="filter-selects">
                        {{-- 選んだら、ボタンを押さなくてもすぐに絞り込む --}}
                        {{-- 期間の選択肢は、この年度の授業にある期間だけ（例：通年・4月1日 - 9月30日・10月1日 - 3月31日） --}}
                        <select name="term" aria-label="期間で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="すべての期間"><selectedcontent></selectedcontent></button>
                            <option value="">すべての期間</option>
                            @foreach ($terms as $value => $label)
                                <option value="{{ $value }}" @selected($term === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        {{-- その時限を含む曜日がある授業（3限 → 「水曜 3〜5限」の授業も入る） --}}
                        <select name="period" aria-label="時限で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="すべての時限"><selectedcontent></selectedcontent></button>
                            <option value="">すべての時限</option>
                            @for ($p = 1; $p <= $maxPeriod; $p++)
                                <option value="{{ $p }}" @selected($period === $p)>{{ $p }}限</option>
                            @endfor
                        </select>
                        <select name="grade" aria-label="学年で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="すべての学年"><selectedcontent></selectedcontent></button>
                            <option value="">すべての学年</option>
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}" @selected($grade === $g)>{{ $g }}年</option>
                            @endfor
                        </select>
                        <select name="class_id" aria-label="クラスで絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="すべてのクラス"><selectedcontent></selectedcontent></button>
                            <option value="">すべてのクラス</option>
                            <option value="none" @selected($classId === 'none')>クラスなし</option>
                            @foreach ($classes as $class)
                                <option value="{{ $class->id }}" @selected($classId === $class->id)>{{ $class->name }}</option>
                            @endforeach
                        </select>
                        <select name="students" aria-label="生徒数で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="すべての生徒数"><selectedcontent></selectedcontent></button>
                            <option value="">すべての生徒数</option>
                            @foreach ($studentRanges as $value => $range)
                                <option value="{{ $value }}" @selected($students === (string) $value)>{{ $range['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- 検索しても、いまの並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="year" value="{{ $year->year }}">
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    {{-- 絞り込んでいるときだけ出す（年度はそのまま） --}}
                    @if ($filtering)
                        <a class="clear-link" href="{{ route('admin.subjects.index', ['year' => $year->year]) }}">クリア</a>
                    @endif
                </form>
            </div>

            {{-- data-ajax-list：この中の見出し（data-ajax が付いたリンク）を押すと、リロードせずにここだけ入れ替わる --}}
            <div data-ajax-list>
                @include('admin.subjects.partials.list')
            </div>
        </div>
    </div>
</main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush