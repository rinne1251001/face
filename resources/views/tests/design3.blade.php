@extends('layouts.app')
@section('title', 'ページネーション')
@push('styles')
    <style>
        .pagination1 { display: flex; justify-content: center; align-items: center; gap: 8px; margin-top: 20px; font-size: 14px; }
        .pagination1 a, .pagination1 span { padding: 6px 12px; border: 1px solid var(--color-font-light); border-radius: 4px; text-decoration: none; color: var(--color-font); }
        .pagination1 span { background: var(--color-main); color: var(--color-bg); border-color: var(--color-main); }

        .pagination2,
        .pagination2 > div,
        .pagination2 .cur {
            display: flex;
            justify-content: center;
            align-items: center;
            transition: .2s;
        }
        .pagination2 {
            gap: 30px;
            font-size: 1.1em;
        }
        .pagination2 > div { gap: 10px; }
        .pagination2 span {
            color: var(--color-main);
            cursor: default;
        }
        .pagination2 .cur {
            color: var(--color-white);
            background-color: var(--color-main);
            border-radius: 50%;
            width: 2em;
            height: 2em;
        }
        .pagination2 a:hover { color: var(--color-accent); }

        .pagination3,
        .pagination3 a,
        .pagination3 .cur {
            display: flex;
            justify-content: center;
            align-items: center;
            transition: .2s;
        }
        .pagination3 { gap: 10px; }
        .pagination3 a,
        .pagination3 .cur {
            padding: 10px 12px;
            border: var(--color-main) 1px solid;
        }
        .pagination3 span {
            color: var(--color-main);
        }
        .pagination3 .cur,
        .pagination3 a:hover {
            color: var(--color-white);
            background-color: var(--color-main);
        }

        .pagination4,
        .pagination4 a,
        .pagination4 .cur {
            display: flex;
            justify-content: center;
            align-items: center;
            transition: .2s;
        }
        .pagination4 { gap: 10px; }
        .pagination4 a,
        .pagination4 .cur {
            width: 2.5em;
            height: 2.5em;
            border: var(--color-main) 1px solid;
            border-radius: 50%;
        }
        .pagination4 span {
            color: var(--color-main);
        }
        .pagination4 .cur,
        .pagination4 a:hover {
            color: var(--color-white);
            background-color: var(--color-main);
        }
    </style>
@endpush

@section('content')

<div style="display: grid; padding: 30px; gap: 40px;">

    <div class="pagination1">
        <a href="#">前へ</a>
        <span>2 / 9</span>
        <a href="#">次へ</a>
    </div>

    <div class="pagination2">
        <a href="#">&lt;</a>
        <div>
            <a href="#">1</a>
            <a href="#">2</a>
            <span class="cur">3</span>
            <a href="#">4</a>
            <span>...</span>
            <a href="#">9</a>
        </div>
        <a href="#">&gt;</a>
    </div>

    <div class="pagination3">
        <a href="#">1</a>
        <a href="#">2</a>
        <span class="cur">3</span>
        <a href="#">4</a>
        <a href="#">5</a>
        <span>...</span>
        <a href="#">9</a>
    </div>

    <div class="pagination4">
        <a href="#">1</a>
        <a href="#">2</a>
        <span class="cur">3</span>
        <a href="#">4</a>
        <a href="#">5</a>
        <span>...</span>
        <a href="#">9</a>
    </div>

</div>

@endsection
@push('scripts')
    <script></script>
@endpush