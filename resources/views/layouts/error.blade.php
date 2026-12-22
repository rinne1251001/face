<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Rollin')</title>
    <meta name="description" content="顔認証出席確認アプリ">
    <meta property="og:site_name" content="Rollin">
    <meta property="og:image" content="{{ asset('images/ogp.png') }}">
    <link rel="icon" href="{{ asset('images/favicon.ico') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')
    <style nonce="{{ Vite::cspNonce() }}">
        @media (max-width: 767px) {
            .pc-header {
                display: grid;
            }
        }
    </style>
</head>
<body>
    <header class="pc-header">
        <div></div>
        <img class="logo" src="{{ asset('images/logo.png') }}" alt="Rollin">
        <div></div>
    </header>
    @yield('content')
    @stack('scripts')
</body>
</html>