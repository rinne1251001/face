{{-- 管理者・教師で共通のログイン画面（$title と $action はコントローラーから渡す） --}}
@extends('layouts.app')
@section('title', $title)

@section('content')
<main class="main">
    <div class="content-wrapper">
        <h1>{{ $title }}</h1>
        <form method="POST" action="{{ $action }}">
        @csrf
        <p><label>ログインID<br><input name="login_id" value="{{ old('login_id') }}" required autofocus></label></p>
        <p><label>パスワード<br><input type="password" name="password" required></label></p>
        <label class="checkbox">
            <input type="checkbox"><input type="checkbox" name="remember" value="1">
            <svg><use href="#check" /></svg>
            ログイン状態を保持する
        </label><br>
        @error('login_id')<p class="error">{{ $message }}</p>@enderror
        <button>ログイン</button>
        </form>
        @if (request()->routeIs('admin.*') || request()->routeIs('teacher.*'))
            <p><a href="{{ $otherLink['url'] }}">{{ $otherLink['label'] }}</a></p>
        @endif
    </div>
</main>
@endsection
