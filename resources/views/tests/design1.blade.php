@extends('layouts.app')
@section('title', 'チェックボックス')
@push('styles')
    <style>
        .checkbox1 input { accent-color: var(--color-main); }

        .checkbox2 {
            justify-self: start;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            stroke: var(--color-font-light);
            cursor: pointer;
            transition: .2s;

            & input { position: absolute; opacity: 0; }
            & svg {
                box-sizing: border-box;
                width: 1.4em;
                height: 1.4em;
                padding: 4px;
                border: 1.5px solid var(--color-font-light);
                border-radius: 50%;
                margin-top: 1px;
            }
            &:has(:checked) {
                color: var(--color-main);
                stroke: var(--color-bg);
                font-weight: bolder;
                & svg {
                    background: var(--color-main);
                    border-color: var(--color-main);
                }
            }
            @media (hover: hover) {
                &:hover {
                    opacity: .8;
                }
            }
        }

        .checkbox3 {
            justify-self: start;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 5px 20px;
            border: 1.5px solid var(--color-font-light);
            border-radius: 30px;
            stroke: var(--color-font-light);
            transition: .2s;
            cursor: pointer;

            & input { position: absolute; opacity: 0; }
            & svg   {
                width: 19.2px;
                height: 15.6px;
                margin-top: 2px;
            }
            &:has(:checked) {
                color: var(--color-bg);
                stroke: var(--color-bg);
                background: var(--color-main);
                border-color: var(--color-main);
            }
            @media (hover: hover) {
                &:hover {
                    opacity: .8;
                }
            }
        }

        .checkbox4 {
            justify-self: start;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 5px 20px;
            border: 1.5px solid var(--color-font-light);
            stroke: var(--color-font-light);
            transition: .2s;
            cursor: pointer;

            & input { position: absolute; opacity: 0; }
            & svg   {
                width: 19.2px;
                height: 15.6px;
                margin-top: 2px;
            }
            &:has(:checked) {
                color: var(--color-bg);
                stroke: var(--color-bg);
                background: var(--color-main);
                border-color: var(--color-main);
            }
            @media (hover: hover) {
                &:hover {
                    opacity: .8;
                }
            }
        }

        .checkbox5 {
            justify-self: start;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 5px 20px;
            border: 1.5px solid var(--color-font-light);
            border-radius: 30px;
            background-color: var(--color-font-light);
            color: var(--color-bg);
            transition: .2s;
            cursor: pointer;

            & input { position: absolute; opacity: 0; }
            & svg {
                box-sizing: border-box;
                width: 1.2em;
                height: 1.2em;
                padding: 4px;
                background: var(--color-white);
                border-radius: 50%;
                margin-top: 1px;
            }
            &:has(:checked) {
                background: var(--color-main);
                stroke: var(--color-main);
                border-color: var(--color-main);
            }
            @media (hover: hover) {
                &:hover {
                    opacity: .8;
                }
            }
        }

        .checkbox6 {
            justify-self: start;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 5px 20px;
            border: 1.5px solid var(--color-font-light);
            background-color: var(--color-font-light);
            color: var(--color-bg);
            transition: .2s;
            cursor: pointer;

            & input { position: absolute; opacity: 0; }
            & svg {
                box-sizing: border-box;
                width: 1.2em;
                height: 1.2em;
                padding: 4px;
                background: var(--color-white);
                margin-top: 1px;
            }
            &:has(:checked) {
                background: var(--color-main);
                stroke: var(--color-main);
                border-color: var(--color-main);
            }
            @media (hover: hover) {
                &:hover {
                    opacity: .8;
                }
            }
        }
    </style>
@endpush

@section('content')

<div style="display: grid; padding: 30px; gap: 20px;">

    <label>
        <input type="checkbox">
        デフォルト
    </label>

    <label class="checkbox1">
        <input type="checkbox">
        チェックボックス１
    </label>

    <label class="checkbox2">
        <input type="checkbox">
        <svg><use href="#check" /></svg>
        チェックボックス２
    </label>

    <label class="checkbox3">
        <input type="checkbox">
        <svg><use href="#check" /></svg>
        チェックボックス３
    </label>

    <label class="checkbox4">
        <input type="checkbox">
        <svg><use href="#check" /></svg>
        チェックボックス４
    </label>

    <label class="checkbox5">
        <input type="checkbox">
        <svg><use href="#check" /></svg>
        チェックボックス５
    </label>

    <label class="checkbox6">
        <input type="checkbox">
        <svg><use href="#check" /></svg>
        チェックボックス６
    </label>

</div>

@endsection
@push('scripts')
    <svg xmlns="http://www.w3.org/2000/svg" xml:space="preserve" style="display: none;">
        <symbol id="check" viewBox="0 0 32 26">
            <path d="m4.5 14.4 7 7 16-17" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" stroke-miterlimit="10" fill="none"/>
        </symbol>
    </svg>
@endpush