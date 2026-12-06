@extends('layouts.app')
@section('title', '顔写真の登録')
@push('styles')
    <style>
        .camera-container {
            display: grid;
            justify-content: center;
            gap: 10px;
            padding-block: 20px;
            color: var(--color-main);
        }
        #status {
            text-align: center;
            font-size: 1.08em;
            font-weight: bolder;
        }
        .camera-container > div:nth-child(3) {
            display: flex;
            justify-content: center;
            flex-wrap: wrap;
            gap: 6px;
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div id="face-register" data-store-url="{{ route('admin.faces.store', $student) }}">
            <div class="page-header">
                <h1>顔写真の登録：{{ $student->name }}（{{ $student->student_number }}）</h1>
                <div>
                    <a class="btn" href="{{ route('admin.students.edit', $student) }}">編集</a>
                    <a class="btn-white" href="{{ route('admin.students.index') }}">生徒一覧</a>
                </div>
            </div>

            <div class="camera-container">
                <p id="status">画面を準備しています…</p>

                <div class="camera">
                    <video id="video" autoplay muted playsinline></video>
                    <canvas id="overlay"></canvas>
                </div>

                <div>
                    <button class="btn" id="captureBtn" disabled>撮影開始（5枚）</button>
                    <button class="btn" id="saveBtn" disabled>登録する</button>
                    <button class="btn" id="resetBtn">撮り直す</button>
                </div>
            </div>

            <div id="thumbs" class="thumbs"></div>
        </div>
    </div>
</main>
@endsection

@push('scripts')
    @include('partials.script-check')
    @vite('resources/js/face-register.js')
@endpush
