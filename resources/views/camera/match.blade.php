<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $camera->classroom->name }}の出席受付</title>
    <meta name="description" content="顔認証出席確認アプリ">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta property="og:site_name" content="Rollin">
    <meta property="og:image" content="{{ asset('images/ogp.png') }}">
    <link rel="icon" href="{{ asset('images/favicon.ico') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style nonce="{{ Vite::cspNonce() }}">
        header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            color: var(--color-main);
            font-size: clamp(14px, 1.1vw, 20px);
            font-weight: bold;
            background: var(--color-bg);
            box-shadow: 0 3px 12px rgb(90 60 30 / 7%);
            padding: 10px 20px;
            position: relative;
            z-index: 10;
        }
        header h1 {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            column-gap: 24px;
            row-gap: 5px;
        }
        header h1 .lesson {
            display: flex;
            flex-wrap: wrap; /* 1行に入らないときは、授業名と時限を2行にする（2行にしても入らないときだけ、中で折り返す） */
            align-items: flex-end;
            gap: 2px 7px;    /* 行の間 2px・横の間 7px */
        }
        header h1 .lesson-name { font-size: 1.3em; }
        header > div:nth-child(2) {
            display: flex;
            align-items: center;
            gap: 10px;
            white-space: nowrap;
        }
        .main {
            padding-top: 20px;
        }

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
        .read-status h2 {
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

        /* パスワードを聞く画面（見た目の枠は、メッセージのモーダルと同じ .flash-modal） */
        .unlock-form {
            display: grid;
            gap: 14px;
            padding: 28px 24px 24px;
        }
        .unlock-form h2 {
            font-weight: bold;
            color: var(--color-main);
        }
        .unlock-form .note {
            font-size: 0.85em;
            color: color-mix(in srgb, var(--color-font), transparent 20%);
        }
        .unlock-form .input-error:empty {
            display: none;
        }
        .unlock-form .button-group {
            justify-content: flex-end;
        }

        @media (max-width: 1100px) {
            .company-banner {
                display: inline-flex;
            }
        }
    </style>
</head>
<body>

    <header>
        {{-- いまの授業（例：ITパスポート対策　金曜1限（8:30~9:00））。受付時間の外は「受付時間外」と次の授業 --}}
        <h1 id="lessonTitle">
            @foreach ($header['lessons'] as $lesson)
                <span class="lesson"><span class="lesson-name">{{ $lesson['title'] }}</span><span>{{ $lesson['sub'] }}</span></span>
            @endforeach
        </h1>
        <div>
            <p>{{ $camera->classroom->name }}</p>
            {{-- ログアウトもパスワードがいる（押すとパスワードを聞く画面が出る。face-checkin.js） --}}
            <button type="button" class="company-banner" id="logoutBtn">
                ログアウト
                <span>›</span>
            </button>
        </div>
    </header>

    <main class="main">
        <div class="content-wrapper">

            @include('partials.face-config')
            {{-- data-kiosk … 教室に置いたカメラの画面（face-checkin.js が、先生の画面と動きを変える） --}}
            {{-- data-mode・data-paused … いまの受付の方法と、一時停止中か（カメラの行に入っている。Camera::checkinState()） --}}
            {{-- data-owner … 端末に保存する分を、だれの分か（このカメラ）ごとに分ける ／ data-timezone … 「その日」を数えるタイムゾーン --}}
            {{-- data-challenge-pool … 使い捨ての値を、何個まで先にもらっておくか（回線が切れている間に顔認証できる人数） --}}
            <div id="face-checkin"
                 data-kiosk
                 data-owner="camera:{{ $camera->id }}"
                 data-timezone="{{ config('app.timezone') }}"
                 data-challenge-pool="{{ $challengePool }}"
                 data-card-url="{{ route('camera.checkin.card') }}"
                 data-checkin-url="{{ route('camera.checkin.store') }}"
                 data-challenges-url="{{ route('camera.checkin.challenges') }}"
                 data-lessons-url="{{ route('camera.lessons') }}"
                 data-mode-url="{{ route('camera.mode') }}"
                 data-logout-url="{{ route('camera.logout') }}"
                 data-mode="{{ $state['mode'] }}"
                 data-paused="{{ $state['paused'] ? '1' : '0' }}"
                 data-open="{{ $header['open'] ? '1' : '0' }}"
                 data-asset-version="{{ Vite::manifestHash() }}">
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

                    {{-- 受付一時停止・顔認証のみ・入校証のみ は、押すとパスワードを聞く（リーダー接続はそのまま押せる） --}}
                    <div>
                        <button class="btn" id="toggleBtn" disabled>受付を一時停止</button>
                        {{-- はじめて使うパソコンでは、このボタンからリーダーを選ぶ（2回目からは自動でつながる） --}}
                        <button class="btn" id="readerBtn" disabled>リーダー接続</button>
                        {{-- 受付の方法の切り替え（ふだんは「入校証をかざす → 顔認証」）。押すとその方法になり、もう一度押すと元に戻る --}}
                        <button class="btn" id="faceOnlyBtn" disabled>顔認証のみ</button>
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
                </div>

                {{-- 受付の結果は、直前の1人だけを出す（3分たったら消す。face-checkin.js の addLog()） --}}
                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>名前</th>
                                <th>授業</th>
                                <th>結果</th>
                                <th>日時</th>
                            </tr>
                        </thead>
                        <tbody id="log">
                            <tr><td></td><td></td><td></td><td></td></tr>
                        </tbody>
                    </table>
                </div>

            </div>
        </div>
    </main>

    {{-- パスワードを聞く画面（ボタンを押したときに face-checkin.js が開く） --}}
    {{-- 先生のログインIDとパスワード、または、ログインIDを空にしてこのカメラのパスワード --}}
    <dialog id="unlockDialog" class="flash-modal">
        <form id="unlockForm" class="unlock-form" autocomplete="off">
            <h2 id="unlockTitle">パスワードを入力してください</h2>
            <p class="note">先生のログインIDとパスワードを入力してください。<br>このカメラのパスワードを使うときは、ログインIDを空欄にしてください。</p>
            <div class="input">
                <label for="unlockLoginId">ログインID</label>
                <input id="unlockLoginId" name="login_id" maxlength="50" autocomplete="off">
            </div>
            <div class="input">
                <label for="unlockPassword">パスワード</label>
                <input id="unlockPassword" type="password" name="password" required autocomplete="off">
            </div>
            <p class="input-error" id="unlockError"></p>
            <div class="button-group">
                <button type="button" class="btn-white" id="unlockCancel">キャンセル</button>
                <button class="btn" id="unlockSubmit">OK</button>
            </div>
        </form>
    </dialog>


    {{-- 記録されなかった受付の一覧（いつ・入校証か顔認証か・なぜか。特徴量や入校証の IDm は残していない） --}}
    {{-- 先生の画面だけ「一覧を消す」を出す（カメラの画面は、3日たつと自動で消える） --}}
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
    @if (session('status') || session('error'))
        <dialog id="flash-modal" @class(['flash-modal', 'is-error' => session('error')])>
            <div class="flash-modal-content" tabindex="-1" autofocus>
                <form method="dialog">
                    <button class="flash-modal-close" aria-label="閉じる">×</button>
                </form>
                @if (session('status'))
                    <p>{{ session('status') }}</p>
                @endif
                @if (session('error'))
                    <p>{{ session('error') }}</p>
                @endif
            </div>
        </dialog>
        <script nonce="{{ Vite::cspNonce() }}">
            document.addEventListener('DOMContentLoaded', () => {
                const flashModal = document.getElementById('flash-modal');

                // ページを開いたらすぐに表示する（showModal で開くと、背景が暗くなり Esc キーでも閉じられる）
                flashModal.showModal();

                // 背景を押したら閉じる（背景を押すと、中身ではなく dialog 自体がクリックされたことになる）
                flashModal.addEventListener('click', (e) => {
                    if (e.target === flashModal) {
                        flashModal.close();
                    }
                });
            });
        </script>
    @endif

</body>
</html>