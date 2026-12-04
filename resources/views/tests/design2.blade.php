@extends('layouts.app')
@section('title', 'セレクトボックス')
@push('styles')
    <style>
        .selectbox1 {
            outline: none;
            border: var(--color-font) 1px solid;
            padding: 10px 50px 10px 20px;
            appearance: none;
            background:
                linear-gradient(to bottom left,  var(--color-font) 50%, transparent 50%) right 25px center / 5px 6px no-repeat,
                linear-gradient(to bottom right, var(--color-font) 50%, transparent 50%) right 20px center / 5px 6px no-repeat;
        }

        .selectbox2 {
            outline: none;
            color: var(--color-main);
            border: var(--color-main) 1px solid;
            padding: 10px 50px 10px 20px;
            appearance: none;
            background:
                linear-gradient(to bottom left,  var(--color-main) 50%, transparent 50%) right 25px center / 5px 6px no-repeat,
                linear-gradient(to bottom right, var(--color-main) 50%, transparent 50%) right 20px center / 5px 6px no-repeat;
        }

        .selectbox3 {
            appearance: base-select;
            align-items: center;
            width: min(100%, 15rem);
            padding: 1rem .7rem 1rem 1rem;
            border: none;
            border-radius: 0;
            background: var(--color-main);
            color: var(--color-white);
            cursor: pointer;

            & selectedcontent {
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
            }

            /* 開いている間は、選んだ名前の代わりに見出しを出す */
            &:open selectedcontent { display: none; }
            &:open > button::before { content: attr(data-placeholder); }

            &::picker-icon { content: "\25BE"; transition: rotate .2s; }
            &:open::picker-icon { rotate: -180deg; }

            &::picker(select) {
                appearance: base-select;
                width: anchor-size(width);
                max-height: min(15rem, 100%);
                border: none;
                scrollbar-width: none;
                position-try-fallbacks: none;
                clip-path: inset(0 0 100% 0);
                transition: .2s allow-discrete;
            }
            &:open::picker(select) {
                clip-path: inset(0);
                @starting-style { clip-path: inset(0 0 100% 0); }
            }

            & option {
                display: block;
                padding: 1rem;
                background: var(--color-sub);
                color: var(--color-font);
                text-align: center;

                &:first-of-type:disabled { display: none; }
                &:checked { font-weight: bold; }
                &::checkmark { display: none; }
            }
        }

        .selectbox4 {
            appearance: base-select;
            align-items: center;
            width: min(100%, 350px);
            padding: 5px;
            border: none;
            border-bottom: 2px solid var(--color-main);
            border-radius: 0;
            background: transparent;
            font: 1rem 'Quicksand';
            cursor: pointer;

            /* 選んだ項目の名前 */
            & > button {
                display: block;
                padding: .2em .5em;
                color: var(--color-main);
                font-weight: bolder;
            }

            /* 開いている間は、選んだ名前の代わりに見出しを出す */
            &:open selectedcontent { display: none; }
            &:open > button::before { content: attr(data-placeholder); }

            /* 右側の矢印（開いているときは上下反転） */
            &::picker-icon {
                content: "\25BE";
                margin-right: 15px;
                color: var(--color-main);
                transition: rotate .2s;
            }
            &:open::picker-icon { rotate: -180deg; }

            /* 一覧：下線のすぐ下に出して、左右に 4px ずつはみ出す */
            &::picker(select) {
                appearance: base-select;
                width: calc(anchor-size(width) + 8px);
                max-height: 100%;
                margin-left: -4px;
                border: none;
                background: var(--color-white);
                scrollbar-width: none;
                position-try-fallbacks: none;
                clip-path: inset(0 0 100% 0);
                transition: .2s allow-discrete;
            }
            &:open::picker(select) {
                clip-path: inset(0);
                @starting-style { clip-path: inset(0 0 100% 0); }
            }

            /* 一覧の項目 */
            & option {
                align-items: baseline;
                gap: 10px;
                padding: .5em 1em;
                color: color-mix(in srgb, var(--color-font-light), var(--color-font) 70%);

                &:first-of-type:disabled { display: none; }
                &::checkmark { display: none; }
                &:is(:hover, :focus-visible) {
                    background: color-mix(in srgb, var(--color-font-light), var(--color-white) 90%);
                    outline: none;
                }
            }

            /* 一覧の中の、選んでいる項目にだけチェックを出す */
            & .check {
                opacity: 0;
                width: .8em;
                height: .65em;
                stroke: currentColor;
            }
            & option:checked .check { opacity: 1; }
        }
    </style>
@endpush

@section('content')
<div style="display: grid; padding: 30px; gap: 20px;">

    <select>
        <option selected disabled>デフォルト</option>
        <option>リスト１</option>
        <option>リスト２</option>
        <option>リスト３</option>
    </select>

    <select class="selectbox1">
        <option selected disabled>セレクトボックス１</option>
        <option>リスト１</option>
        <option>リスト２</option>
        <option>リスト３</option>
    </select>

    <select class="selectbox2">
        <option selected disabled>セレクトボックス２</option>
        <option>リスト１</option>
        <option>リスト２</option>
        <option>リスト３</option>
    </select>

    <select class="selectbox3">
        <button data-placeholder="セレクトボックス３"><selectedcontent></selectedcontent></button>
        <option selected disabled>セレクトボックス３</option>
        <option>リスト１</option>
        <option>リスト２</option>
        <option>リスト３</option>
    </select>

    <select class="selectbox4">
        <button data-placeholder="セレクトボックス４"><selectedcontent></selectedcontent></button>
        <option selected disabled>セレクトボックス４</option>
        <option><svg class="check"><use href="#check" /></svg>リスト１</option>
        <option><svg class="check"><use href="#check" /></svg>リスト２</option>
        <option><svg class="check"><use href="#check" /></svg>リスト３</option>
    </select>

</div>
@endsection
@push('scripts')
    <svg xmlns="http://www.w3.org/2000/svg" xml:space="preserve" style="display: none;">
        <symbol id="check" viewBox="0 0 32 26">
            <path d="m4.5 14.4 7 7 16-17" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" stroke-miterlimit="10" fill="none"/>
        </symbol>
    </svg>
@endpush