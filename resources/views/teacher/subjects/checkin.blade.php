@extends('layouts.app')
@section('title', $subject->name.' の出席受付')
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

        /* カメラの上に重ねる案内（すりガラス）。face-checkin.js の showNotice() が出し入れする */
        .camera-notice {
            position: absolute; inset: 0; /* カメラの少し内側で、全体にかぶせる */
            display: flex; align-items: center; justify-content: center;
            padding: 3% 4%;
            color: var(--color-font); text-align: center;
            pointer-events: none;
            /* すりガラス */
            background-color: rgba(255, 255, 255, 0.25);
            backdrop-filter: blur(23px);
            -webkit-backdrop-filter: blur(23px);
        }
        .camera-notice[hidden] {
            display: none;
        }
        .camera-notice > div {
            background-color: var(--color-main);
            color: var(--color-white);
            display: flex; flex-direction: column; gap: 0.4em;
            padding: max(30px, calc(var(--camera-w) / 18)) max(20px, calc(var(--camera-w) / 18));
            border-radius: 20px;
            box-shadow: 0 4px 12px 0 rgba(0, 0, 0, 0.1);;
        }
        /* 顔認証の間は、顔が見えるように上に細く出す（下は文字の高さまで）
           顔の向きや傾きが見えるように、すりガラス（ぼかしと白い膜）は付けない。文字の枠（> div）の色はそのまま */
        .camera-notice.is-top {
            bottom: auto;
            background-color: transparent;
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
        }
        /* 文字の大きさはカメラの幅（--camera-w）に合わせる。HTML の文字なので、拡大してもぼやけない */
        .camera-notice-title {
            font-size: min(2em, calc(var(--camera-w) / 18)); font-weight: bold; line-height: 1.3; text-wrap: balance;
        }
        .camera-notice-sub {
            font-size: min(1.2em, calc(var(--camera-w) / 30)); line-height: 1.4; text-wrap: balance;
        }
        .camera-notice-sub:empty {
            display: none;
        }

        .status-container {
            display: grid;
            gap: 15px;
            padding-block: 20px 40px;
        }

        .read-status {
            margin-top: 20px;
            padding: 16px 20px;
            background-color: var(--color-sub);
            color: color-mix(in srgb, var(--color-font), transparent 20%);
        }
        .read-status h2,
        .period-container h2 {
            font-weight: bold;
            padding-bottom: 2px;
        }

        /* 回線が切れていて、端末に保存している受付の数（face-checkin.js が書き換える） */
        .pending-status {
            margin-top: 6px;
            font-weight: bold;
            color: var(--color-error-font, #c0392b);
        }

        /* 記録されなかった受付の一覧（face-checkin.js が開く。見た目の枠は、メッセージのモーダルと同じ .flash-modal） */
        .failed-status button {
            margin-left: 8px;
        }
        .failed-list {
            display: grid;
            gap: 12px;
            padding: 24px;
            max-width: min(640px, 92vw);
        }
        .failed-list ul {
            max-height: 50vh;
            overflow-y: auto;
            padding-left: 1.2em;
            list-style: disc;
        }

        .period-container {
            color: color-mix(in srgb, var(--color-font), transparent 20%);
            border: var(--color-main) 1px solid;
            padding: 16px 20px;
        }
        .period-container > div {
            display: flex;
            align-items: center;
            gap: 10px;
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
        {{-- 何限の出席かは、送り先の URL（?period=）で伝える --}}
        {{-- data-card-url … 入校証をかざしたときの送り先 ／ data-checkin-url … 顔認証の送り先 --}}
        {{-- data-challenges-url … 顔認証で使う使い捨ての値をもらう先（face-checkin.js が先にもらっておく） --}}
        {{-- data-challenge-pool … 使い捨ての値を、何個まで先にもらっておくか（回線が切れている間に顔認証できる人数） --}}
        {{-- data-owner … 端末に保存する分を、だれの分か（この先生）ごとに分ける ／ data-timezone … 「その日」を数えるタイムゾーン --}}
        <div id="face-checkin"
             data-owner="teacher:{{ auth('teacher')->id() }}"
             data-timezone="{{ config('app.timezone') }}"
             data-challenge-pool="{{ $challengePool }}"
             data-card-url="{{ route('teacher.checkin.card', [$subject, 'period' => $period]) }}"
             data-checkin-url="{{ route('teacher.checkin.store', [$subject, 'period' => $period]) }}"
             data-challenges-url="{{ route('teacher.checkin.challenges', $subject) }}"
             data-server-time-ms="{{ $serverTimeMs }}">
            <div class="page-header">
                <h1>{{ $subject->name }}（{{ \App\Models\Subject::DAYS[$today->dayOfWeekIso] }}）{{ $period }}限出席受付（{{ $window->opensAt->format('G:i') }}~{{ $window->startsAt->format('G:i') }}）</h1>
                <div>
                    <a class="btn" href="{{ route('teacher.subjects.attendance', $subject) }}">出席一覧</a>
                </div>
            </div>

            <div class="camera-container">
                <p id="status">画面を準備しています…</p>

                {{-- カメラ映像の上に、canvas（顔の枠）と、すりガラスの案内（「入校証をかざしてください」や、入校証の持ち主の名前）を重ねる。案内の中身は face-checkin.js の showNotice() が入れる --}}
                <div class="camera">
                    <video id="video" autoplay muted playsinline></video>
                    <canvas id="overlay"></canvas>
                    <div class="camera-notice" id="notice" hidden>
                        <div>
                            <p class="camera-notice-title" id="noticeTitle"></p>
                            <p class="camera-notice-sub" id="noticeSub"></p>
                        </div>
                    </div>
                </div>

                <div>
                    <button class="btn" id="toggleBtn" disabled>受付一時停止</button>
                    {{-- はじめて使うパソコンでは、このボタンからリーダーを選ぶ（2回目からは自動でつながる） --}}
                    <button class="btn" id="readerBtn" disabled>リーダー接続</button>
                    {{-- 受付の方法の切り替え（ふだんは「入校証をかざす → 顔認証」）。押すとその方法になり、もう一度押すと元に戻る --}}
                    {{-- 顔認証のみ … リーダーがないとき・入校証を忘れた生徒がいるとき --}}
                    <button class="btn" id="faceOnlyBtn" disabled>顔認証のみ</button>
                    {{-- 入校証のみ … 顔認証をしないで、かざした時点で記録する（カメラが使えないときは、自動でこれになる） --}}
                    <button class="btn" id="cardOnlyBtn" disabled>入校証のみ</button>
                </div>
            </div>

            <div class="status-container">
                {{-- 入校証リーダーの状態（未接続・接続中・接続済み） --}}
                <div class="read-status">
                    <h2>入校証リーダーの状態</h2>
                    <p id="readerStatus">入校証リーダー：未接続</p>
                    {{-- 回線が切れていて、端末に保存している受付の数（face-checkin.js が書き換える。0件なら隠す） --}}
                    <p id="pendingStatus" class="pending-status" role="status" hidden></p>
                    {{-- あとから送れたが記録にならなかった受付・断られた受付の数と、一覧のボタン（face-checkin.js。0件なら隠す） --}}
                    <p id="failedStatus" class="pending-status failed-status" role="status" hidden>
                        <span id="failedText"></span><button type="button" class="btn-white" id="failedShow">一覧</button>
                    </p>
                </div>

                {{-- 2時限以上続く授業は、ここで受け付ける時限を切り替える --}}
                @if (count($periods) > 1)
                    <div class="period-container">
                        <h2>時限</h2>
                        <div>
                            @foreach ($periods as $p)
                                @if ($p === $period)
                                    <div>{{ $p }}限</div>
                                @else
                                    <a class="btn-action" href="{{ route('teacher.checkin.show', [$subject, 'period' => $p]) }}">{{ $p }}限</a>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            {{-- 受付時間（出席・遅刻の分かれ目）。この時間の外は受け付けないので、手動で登録する --}}
            @if ($wrongDay)
                <p>※ 今日はこの授業の日ではありません（{{ $subject->schedule_label }}{{ $dayNote ? "／今日は{$dayNote}" : '' }}）。今日の日付で記録されるので注意してください。</p>
            @endif

            <div class="table-container">
                <table>
                    <caption>
                        <div>
                            <p>{{ $today->format('Y年n月j日') }}（{{ \App\Models\Subject::DAYS[$today->dayOfWeekIso] }}）</p>
                            {{-- recordedCount … 出席を記録するたびに face-checkin.js が書き換える（この id がないと、記録のあとにエラーになる） --}}
                            <p><span id="recordedCount">{{ $recordedCount }}</span> / {{ $studentCount }}人</p>
                        </div>
                    </caption>
                    <thead><tr><th>時刻</th><th>名前</th><th>クラス</th><th>結果</th></tr></thead>
                    <tbody id="log"></tbody>
                </table>
            </div>
        </div>
    </div>
</main>
@endsection

@push('scripts')
    {{-- 記録されなかった受付の一覧（いつ・入校証か顔認証か・なぜか。特徴量や入校証の IDm は残していない） --}}
    <dialog id="failedDialog" class="flash-modal">
        <div class="failed-list">
            <h2>記録されなかった受付</h2>
            <p class="note">回線が切れていた間の受付のうち、出席の記録にならなかったものです。出席一覧で、該当する生徒の出欠を確かめてください。</p>
            <ul id="failedList"></ul>
            <div class="button-group">
                <button type="button" class="btn-white" id="failedClose">閉じる</button>
                <button type="button" class="btn" id="failedClear">一覧を消す</button>
            </div>
        </div>
    </dialog>
    @include('partials.script-check')
    @vite('resources/js/face-checkin.js')
@endpush