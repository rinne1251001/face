{{-- 管理者・教師・カメラで共通のログイン画面（$title と $action はコントローラーから渡す） --}}
@extends('layouts.app')
@section('title', $title)
@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
    .form {
        width: min(100%, 300px);
        margin-inline: auto;
    }
</style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <form class="form" method="POST" action="{{ $action }}">
            <h1 style="font-size: 1.5rem; font-weight: 800;">{{ $title }}</h1>
            @csrf
            <div>
                <div class="input">
                    <label for="login_id">ログインID</label>
                    <input id="login_id" name="login_id" value="{{ old('login_id') }}" required autofocus>
                </div>
                @foreach ($errors->get('login_id') as $message)
                    <p class="input-error">{{ $message }}</p>
                @endforeach
            </div>

            <div>
                <div class="input">
                    <label for="password">パスワード</label>
                    <input id="password" name="password" type="password" required>
                </div>
                @foreach ($errors->get('password') as $message)
                    <p class="input-error">{{ $message }}</p>
                @endforeach
            </div>

            @if (request()->routeIs('camera.*'))
                {{-- カメラは、いつも保持する（Camera\LoginController::login()） --}}
                <p>ログアウトするまで、ログインしたままになります。</p>
            @else
                <label class="checkbox">
                    <input type="checkbox" name="remember" value="1">
                    <svg><use href="#check" /></svg>
                    ログイン状態を保持する
                </label>
            @endif

            <div class="form-btn-container">
                <button class="btn">ログイン</button>
                @if (request()->routeIs('admin.*') || request()->routeIs('teacher.*'))
                    <a class="btn-white" href="{{ $otherLink['url'] }}">{{ $otherLink['label'] }}</a>
                @endif
            </div>
            
        </form>
        
    </div>
</main>
@endsection
