@extends('layouts.app')
@section('title', 'input')
@push('styles')
    <style>
        .input1 {
            display: grid;
            gap: 5px;
        }
        .input1 label {
            font-size: 0.8em;
            padding-left: 2px;
        }
        .input1 input {
            min-width: 0;
            border: 1.5px solid var(--color-font-light);
            border-radius: 10px;
            outline: none;
            padding: 7px 10px;
            font-size: 1.05em;
        }
        .input2 input::placeholder {
            color: var(--color-font-light);
            opacity: 0.5;
        }
        .input1-error {
            color: var(--color-accent);
            font-size: 0.8em;
            padding: 2px;
        }

        .input2 {
            display: grid;
            gap: 5px;
        }
        .input2 label {
            font-size: 0.8em;
            padding-left: 2px;
            font-weight: bolder;
            color: var(--color-main);
        }
        .input2 input {
            min-width: 0;
            border: 1.5px solid var(--color-main);
            border-radius: 10px;
            outline: none;
            padding: 7px 10px;
            font-size: 1.05em;
        }
        .input2 input::placeholder {
            color: var(--color-main);
            opacity: 0.5;
        }
        .input2 input:focus {
            outline: 1px solid var(--color-main);
        }
        .input2-error {
            color: var(--color-accent);
            font-size: 0.8em;
            padding: 2px;
        }

        .input3 {
            display: grid;
            gap: 5px;
        }
        .input3 label {
            font-size: 0.8em;
            padding-left: 2px;
            font-weight: bolder;
            color: var(--color-main);
        }
        .input3 input {
            min-width: 0;
            border: none;
            border-bottom: 2px solid var(--color-main);
            outline: none;
            padding: 7px 10px;
            font-size: 1.05em;
        }
        .input3 input::placeholder {
            color: var(--color-main);
            opacity: 0.5;
        }
        .input3 input:focus {
            box-shadow: inset 0 -1px 0 0 var(--color-main);
        }
        .input3-error {
            color: var(--color-accent);
            font-size: 0.8em;
            padding: 2px;
        }
    </style>
@endpush

@section('content')

    <div style="display: grid; padding: 30px; gap: 40px;">

        <div>
            <div class="input">
                <label for="year">デフォルト</label>
                <input placeholder="デフォルト">
            </div>
            <p class="input-error">エラーメッセージ</p>
        </div>

        <div>
            <div class="input1">
                <label for="year">インプット１</label>
                <input placeholder="インプット１">
            </div>
            <p class="input1-error">エラーメッセージ</p>
        </div>

        <div>
            <div class="input2">
                <label for="year">インプット２</label>
                <input placeholder="インプット２">
            </div>
            <p class="input2-error">エラーメッセージ</p>
        </div>

        <div>
            <div class="input3">
                <label for="year">インプット３</label>
                <input placeholder="インプット３">
            </div>
            <p class="input3-error">エラーメッセージ</p>
        </div>

    </div>

@endsection
@push('scripts')
    <script></script>
@endpush