{{--
    エラーページ共通のミニゲーム
    使い方: @include('errors.partials.game', ['code' => '404', 'message' => '...'])
    任意: 'homeUrl' => route('admin.index') など（省略時はトップページ）
--}}
@push('styles')
    <style nonce="{{ Vite::cspNonce() }}">
        .error-game {
            max-width: 640px;
            margin: 24px auto;
            padding: 0 12px;
            text-align: center;
        }
        .error-game__canvas {
            display: block;
            width: 100%;
            height: auto;
            aspect-ratio: 640 / 340;
            background: #fff;
            border: 1px solid #e5e5e5;
            border-radius: 12px;
            touch-action: none;
            user-select: none;
            -webkit-user-select: none;
            cursor: pointer;
        }
        .error-game__status {
            min-height: 1.5em;
            margin: 10px 0 0;
            font-size: 13px;
            color: #5e5e5e;
        }
        .error-game__home {
            display: inline-block;
            margin-top: 12px;
            padding: 8px 20px;
            border-radius: 8px;
            background: #1d9e75;
            color: #fff;
            text-decoration: none;
        }
        .error-game__home:hover {
            background: #0f6e56;
        }
        .visually-hidden {
            position: absolute;
            width: 1px;
            height: 1px;
            margin: -1px;
            overflow: hidden;
            clip: rect(0 0 0 0);
            white-space: nowrap;
        }
    </style>
@endpush

<section class="error-game">
    <h1 class="visually-hidden">{{ $code }} {{ $message }}</h1>

    <canvas
        id="error-game"
        class="error-game__canvas"
        width="640"
        height="340"
        data-code="{{ $code }}"
        data-message="{{ $message }}"
        role="img"
        aria-label="{{ $code }} {{ $message }}。スペースキーかタップでミニゲームが遊べます"
    >
        {{ $code }} | {{ $message }}
    </canvas>

    <p class="error-game__status" data-error-game-status aria-live="polite"></p>

    <a href="{{ $homeUrl ?? url('/') }}" class="error-game__home">トップへ戻る</a>
</section>

@push('scripts')
    @vite('resources/js/error-games/index.js')
@endpush
