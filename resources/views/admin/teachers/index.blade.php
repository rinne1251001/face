@extends('layouts.app')
@section('title', '教師一覧')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
<style>
    :root {
        --avatar-warm-bg: #fae9e5;
        --avatar-warm-color: #b86e62;
        --danger: #b86e62;
    }

    .avatar--warm { background: var(--avatar-warm-bg); color: var(--avatar-warm-color); }
    .name a { display: block; color: var(--color-font); font-weight: 700; color: inherit; text-decoration: none; }
    .name a:hover { text-decoration: underline; }
    td div + div { margin-top: 5px; }
    .subtext { display: block; margin-top: 3px; color: var(--color-font-light); font-size: 11px; color: var(--color-font-light); font-size: 13px; }
    .tags,
    .actions { display: flex; flex-wrap: wrap; gap: 6px; white-space: nowrap; }
    .btn-action { display: inline-block; padding: 4px 8px; border: 1px solid var(--color-font-light); border-radius: 4px; background: var(--color-bg); color: var(--color-main); font-size: 13px; text-decoration: none; }
    .btn-action--delete { color: var(--danger); }
</style>
@endpush
@section('content')

<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>教師一覧（{{ $year->label }}）</h1>
            <a class="btn" href="{{ route('admin.teachers.create', ['year' => $year->year]) }}">＋ 教師を追加</a>
        </div>

        {{-- 受け持ちクラス・担当授業を表示する年度 --}}
        

        <div class="index-container">
            <div class="search-wrapper">
                
                @if ($year)
                    <div class="year-container">
                        @include('admin.partials.year-switch', ['year' => $year])
                        @include('admin.partials.year-lock-notice', ['year' => $year])
                    </div>
                @endif
                
                {{-- 検索フォーム。GET で送るので、検索した状態の URL をブックマーク・共有できる --}}
                <form class="search-container" method="GET" action="{{ route('admin.teachers.index') }}" role="search">
                    <div class="search-row">
                        <input type="search" name="q" value="{{ $q }}" placeholder="名前・ログインID・クラス・授業で検索..." aria-label="教師を検索">
                        <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                    </div>
                    <div class="filter-selects">
                        {{-- 選んだら、ボタンを押さなくてもすぐに絞り込む（受け持ちクラス・担当授業は、選んでいる年度の分で絞り込む） --}}
                        {{-- 担当学年：その学年のクラスを受け持っているか、その学年の授業を担当している教師 --}}
                        <select name="grade" aria-label="担当学年で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="学年"><selectedcontent></selectedcontent></button>
                            <option value="">すべての学年</option>
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}" @selected($grade === $g)>{{ $g }}年</option>
                            @endfor
                        </select>
                        <select name="class_id" aria-label="受け持ちクラスで絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="クラス"><selectedcontent></selectedcontent></button>
                            <option value="">すべてのクラス</option>
                            <option value="none" @selected($classId === 'none')>受け持ちクラスなし</option>
                            @foreach ($classes as $class)
                                <option value="{{ $class->id }}" @selected($classId === $class->id)>{{ $class->name }}</option>
                            @endforeach
                        </select>
                        <select name="subject_id" aria-label="担当授業で絞り込む" onchange="this.form.requestSubmit()">
                            <button data-placeholder="授業"><selectedcontent></selectedcontent></button>
                            <option value="">すべての授業</option>
                            <option value="none" @selected($subjectId === 'none')>担当授業なし</option>
                            @foreach ($subjects as $subject)
                                <option value="{{ $subject->id }}" @selected($subjectId === $subject->id)>{{ $subject->name }}（{{ $subject->schedule_label }}）</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- 検索しても、いまの年度・並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="year" value="{{ $year->year }}">
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    {{-- 絞り込んでいるときだけ出す（年度はそのまま） --}}
                    @if ($filtering)
                        <a class="clear-link" href="{{ route('admin.teachers.index', ['year' => $year->year]) }}">クリア</a>
                    @endif
                </form>
            </div>

            {{-- data-ajax-list：この中の見出し（data-ajax が付いたリンク）を押すと、リロードせずにここだけ入れ替わる --}}
            <div data-ajax-list>
                @include('admin.teachers.partials.list')
            </div>
        </div>

    </div>
</main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush