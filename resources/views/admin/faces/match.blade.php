@extends('layouts.app')
@section('title', '照合テスト')
@push('styles')
    <style nonce="{{ Vite::cspNonce() }}">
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
        .pic-view img {
            max-height: 80vh;
            margin-inline: auto;
        }

        .table-container caption > div {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            padding: 5px 2px;
            color: var(--color-main);
        }
    </style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        @include('partials.face-config')
        {{-- 照合とログ読み込みのURLは、face-match.js がここから読み取る --}}
        <div id="face-match" data-match-url="{{ route('admin.face.match.run') }}" data-logs-url="{{ route('admin.face.match.logs') }}">
            <div class="page-header">
                <h1>照合テスト</h1>
                <div>
                    <a class="btn" href="{{ route('admin.cards.match.show') }}">カードリーダーテスト</a>
                </div>
            </div>

            <div class="camera-container">
                <p id="status">画面を準備しています…</p>

                <div class="camera">
                    <video id="video" autoplay muted playsinline></video>
                    <canvas id="overlay"></canvas>
                </div>

                <div>
                    <button id="cameraBtn" class="btn" disabled>カメラで照合</button>
                    <form method="POST" action="{{ route('admin.face.match.log') }}" class="inline">
                        @csrf
                        <button class="btn">ログを{{ $logEnabled ? '取らない' : '取る' }}</button>
                    </form>
                    <button type="button" id="fileBtn" class="btn" disabled>画像ファイルで照合</button>
                </div>
            </div>

            <div class="pic-view">
                {{-- 画像ファイルで照合したときに、選んだ画像を出す（選ぶまでは隠す） --}}
                <img id="pic-preview" alt="照合した画像" hidden>
                <input type="file" id="fileInput" accept="image/jpeg,image/png" hidden disabled>
            </div>
        </div>

        <div style="display: grid; gap: 20px; padding-top: 15px;">
            <div id="result" class="table-container"></div>

            <div class="table-container">
                <table>
                    <caption>
                        <div>
                            <p>顔認証照合ログ（新しい順に30件）</p>
                        </div>
                    </caption>
                    <thead>
                        <tr>
                            <th>名前（一番似ていた生徒）</th>
                            <th>判定</th>
                            <th>similarity</th>
                            <th>margin</th>
                            <th>real_score</th>
                            <th>live_score</th>
                            <th>created_at</th>
                        </tr>
                    </thead>
                    <tbody id="logs"></tbody>
                </table>
            </div>
        </div>
    </div>
</main>
@endsection

@push('scripts')
    @include('partials.script-check')
    @vite('resources/js/face-match.js')
@endpush