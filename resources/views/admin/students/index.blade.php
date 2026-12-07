@extends('layouts.app')
@section('title', '生徒一覧')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
<style>
/* ボタン */
.btn-action { color: var(--color-main); text-decoration: none; font-size: 13px; padding: 4px 8px; border: 1px solid var(--color-font-light); border-radius: 4px; background: var(--color-bg); }
.btn-action:hover { background: var(--color-bg); }

/* テーブル */
.table-info { display: flex; justify-content: space-between; font-size: 14px; color: var(--color-font-light); margin-bottom: 10px; }

/* 並び替え（見出し全体をリンクにして、どこを押しても並び替わるようにする） */
.sort-link { display: flex; align-items: center; gap: 2px; padding: 12px 16px; color: inherit; text-decoration: none; user-select: none; }
.sort-arrow { font-size: 10px; opacity: .3; }
.sort-arrow.active { opacity: 1; color: var(--color-main); }
[data-ajax-list][aria-busy="true"] { opacity: .5; transition: opacity .2s; } /* 読み込み中は少し薄くする */

/* バッジ・その他 */
.badge-status.inactive { color: var(--color-accent); }
.action-links { display: flex; gap: 8px; }
.year-switch { display: flex; align-items: center; gap: 8px; margin-bottom: 16px; }

/* ページネーション */
.pagination { display: flex; justify-content: center; align-items: center; gap: 8px; margin-top: 20px; font-size: 14px; }
.page-link { padding: 6px 12px; border: 1px solid var(--color-font-light); border-radius: 4px; text-decoration: none; color: var(--color-font); }
.page-link.active { background: var(--color-main); color: var(--color-bg); border-color: var(--color-main); }
</style>
@endpush

@section('content')

<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>生徒一覧（{{ $year->label }}）</h1>
            {{-- 読み取り専用の年度では、追加のボタンを出さない --}}
            @if ($year->isEditable())
                <div>
                    <a class="btn" href="{{ route('admin.students.create', ['year' => $year->year]) }}">＋ 生徒を追加</a>
                    <a class="btn" href="{{ route('admin.students.bulk.create', ['year' => $year->year]) }}">＋ 一斉に追加</a>
                </div>
            @endif
        </div>

        {{-- 年度の切り替え（ほかの年度のクラスでは絞り込めないので、検索の条件は付けずに切り替える） --}}
        <form class="year-switch" method="GET">
            <label for="year-select">年度</label>
            <select id="year-select" class="select-filter" name="year" onchange="this.form.submit()">
                @foreach ($years as $y)
                    <option value="{{ $y->year }}" @selected($y->is($year))>{{ $y->label }}</option>
                @endforeach
            </select>
            <noscript><button class="btn">表示</button></noscript>
        </form>

        @include('admin.partials.year-lock-notice', ['year' => $year])

        {{-- 検索フォーム。GET で送るので、検索した状態の URL をブックマーク・共有できる --}}
        <form class="search-container" method="GET" action="{{ route('admin.students.index') }}" role="search">
            <div style="display: flex;">
                <input type="search" name="q" value="{{ $q }}" placeholder="名前・学籍番号・出席番号・クラスで検索..." aria-label="生徒を検索">
                <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
            </div>
            <div>
                {{-- 選んだら、ボタンを押さなくてもすぐに絞り込む（学科・学年・クラスは、選んでいる年度の在籍で絞り込む） --}}
                <select name="department_id" aria-label="学科で絞り込む" onchange="this.form.requestSubmit()">
                    <button data-placeholder="学科"><selectedcontent></selectedcontent></button>
                    <option value="">すべての学科</option>
                    @foreach ($departments as $department)
                        <option value="{{ $department->id }}" @selected($departmentId === $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
                <select name="grade" aria-label="学年で絞り込む" onchange="this.form.requestSubmit()">
                     <button data-placeholder="学年"><selectedcontent></selectedcontent></button>
                    <option value="">すべての学年</option>
                    @for ($g = 1; $g <= $maxGrade; $g++)
                        <option value="{{ $g }}" @selected($grade === $g)>{{ $g }}年</option>
                    @endfor
                </select>
                <select name="class_id" aria-label="クラスで絞り込む" onchange="this.form.requestSubmit()">
                     <button data-placeholder="クラス"><selectedcontent></selectedcontent></button>
                    <option value="">すべてのクラス</option>
                    <option value="none" @selected($classId === 'none')>クラス未定</option>
                    @foreach ($classes as $class)
                        <option value="{{ $class->id }}" @selected($classId === $class->id)>{{ $class->name }}</option>
                    @endforeach
                </select>
                {{-- 良い・ふつう・要再登録 は、顔写真の一覧の「登録品質」と同じ判定（今のモデルの写真が2枚以上ある生徒だけが当てはまる） --}}
                <select name="faces" aria-label="顔写真で絞り込む" onchange="this.form.requestSubmit()">
                     <button data-placeholder="顔写真で絞り込む"><selectedcontent></selectedcontent></button>
                    <option value="">すべての顔写真</option>
                    @foreach ($faceFilters as $value => $label)
                        <option value="{{ $value }}" @selected($faces === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            {{-- 検索しても、いまの並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
            <input type="hidden" name="year" value="{{ $year->year }}">
            <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
            <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
            {{-- 絞り込んでいるときだけ出す（年度はそのまま） --}}
            @if ($filtering)
                <a class="clear-link" href="{{ route('admin.students.index', ['year' => $year->year]) }}">クリア</a>
            @endif
        </form>

        {{-- data-ajax-list：この中の data-ajax が付いたリンクを押すと、リロードせずにここだけ入れ替わる --}}
        <div data-ajax-list>
            @include('admin.students.partials.list')
        </div>

    </div>
</main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush