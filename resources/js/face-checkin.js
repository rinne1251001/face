// 出席受付（教師の画面）
// 流れ：入校証をリーダーにかざす → カメラの上に持ち主の名前を出す → 顔認証で本人か確かめる → 出席を記録する
// 受付の方法（mode）は、ボタンで次の3つから切り替えられる
//   card_face … 入校証をかざしてから顔認証（ふだんの受付）
//   face      … 顔認証だけ（入校証なし。カメラに顔が写るたびに自動で照合する）
//   card      … 入校証だけ（顔認証なし。かざした時点で出席を記録する。カメラが使えないときは自動でこれになる）
//
// 教室に置いたカメラの画面（camera/match.blade.php。#face-checkin に data-kiosk がある）でも使う。先生の画面と違うところ
//   ・受付の一時停止・受付の方法の切り替え・ログアウトは、パスワードを入れないとできない（サーバーでも確かめる）
//   ・カメラが使えなくても、自動で「入校証のみ」にはしない（先生がパスワードを入れて切り替える）
//   ・受付の結果の表は、直前の1人だけを出し、3分たったら消す
//   ・どの授業の受付かは、サーバーが時刻と教室で決める。画面の上の授業は、表示が変わる時刻に読み込み直す
//
// 回線が不安定なとき（checkin-outbox.js）
//   ・出席を記録する送信（顔認証・入校証のみ）は、送る前に端末（IndexedDB）に保存し、届くまで間隔を延ばしながら送り直す
//     送り直しても同じ request_id・同じ captured_at なので、サーバーで二重に記録されない。画面には「未送信 n 件」を出す
//     送るたびに sent_at（送った時刻。captured_at と同じ時計）を付ける。端末の時計がずれていても、
//     かざしてから何分たまっていたかをサーバーが正しく数えられる（たまりすぎた受付は、いまの時限に記録されず expired が返る）
//   ・返事がない・408・429・5xx は送り直す。それ以外の返事（入力の誤りなど）は送り直さない
//     429・503 に Retry-After（何秒後に送ればよいか）が付いていれば、それより早くは送り直さない
//     200 でも、中身を読めない返事（本文の途中で回線が切れた・フィルターやプロキシが返した画面）は、返事がないのと同じに扱う
//   ・ためておいた受付のうち、1件だけがサーバーのエラー（500 など）になるときは、その件を後にまわして、ほかの受付を先に送る
//     くり返しても送れなければ「記録されなかった受付」にする（flushOutbox()）
//   ・サーバーは、かざした・写した時刻（captured_at）から届くまでの遅れで、ためておいた受付の送り直しかを見分け、
//     受付の場の送信とは別に回数を数える（App\Services\Checkin\QueuedCheckin。端末からは何も付けない）
//   ・入校証＋顔認証で、持ち主を調べる通信ができないときは、顔を撮って「入校証の IDm ＋ 特徴量」として保存し、あとで送る
//   ・あとから送れた受付が、記録にならなかったとき（受付の方法が変わっていた・本人と確認できなかった など）や、
//     送り直しても届かないエラーで断られたときは「記録されなかった受付 n 件」として残し、先生が一覧で確かめられるようにする
//     （生徒には「端末に保存しました」と出ているので、黙って消すと、本人も先生も気づけない）
//   ・送れるのは、この画面を開いている間だけ。先生の画面では、未送信が残ったまま離れようとしたら確かめる
//     離れたあとは、先生のどの画面でも「未送信 n 件」と、この画面へのリンクを出す（app.js）
//   ・保存は、だれの分か（data-owner）ごとに分け、その日のうちだけ残す（日付が変わったら、送れなかった分は「記録されなかった受付」にする）
//   ・使い捨ての値は data-challenge-pool 個まで先にもらっておく（回線が切れても、1クラス分くらいは顔認証を続けられるように）
//
// なりすまし対策（サーバーの使い捨ての値と、動作の確認）
//   ・サーバーが発行した使い捨ての値（nonce）と、求める動作（顔を左右に向ける・うなずく）を、何個か先にもらっておく
//   ・顔認証のたびに1つ使い、求められた動作ができたら、値と動作を一緒に送る（サーバーは、発行した値・動作か、使い回しでないかを確かめる）
import {
    init, startCamera, warmupDetection, attachOverlay, showLabel,
    analyze, averageEmbedding, sleep, esc, MODEL_VERSION,
} from './face-engine.js';
import { CardWatcher } from './felica-reader.js';
import { ACTION_TIMEOUT, ACTION_CHECKS } from './face-actions.js';
import {
    configure as configureStore, dayOf, outbox, failed, challengeStore, deleteCheckinStore,
} from './checkin-outbox.js';

window.faceAppStarted = true;

const root = document.getElementById('face-checkin');
// 端末に保存する分は、だれの分か（teacher:5 ／ camera:3）ごとに分ける。「その日」はサーバーのタイムゾーンで数える
configureStore({ owner: root.dataset.owner, timeZone: root.dataset.timezone });
const statusEl = document.getElementById('status');
const readerStatusEl = document.getElementById('readerStatus');
const pendingStatusEl = document.getElementById('pendingStatus'); // 「未送信 n 件」（ない画面では出さない）
const failedStatusEl = document.getElementById('failedStatus');   // 「記録されなかった受付 n 件」（ない画面では出さない）
const failedTextEl = document.getElementById('failedText');
const failedDialog = document.getElementById('failedDialog');     // 記録されなかった受付の一覧
const failedListEl = document.getElementById('failedList');
const video = document.getElementById('video');
const overlayCanvas = document.getElementById('overlay');
const toggleBtn = document.getElementById('toggleBtn');
const readerBtn = document.getElementById('readerBtn');
const faceOnlyBtn = document.getElementById('faceOnlyBtn');
const cardOnlyBtn = document.getElementById('cardOnlyBtn');
const logEl = document.getElementById('log');
const recordedCountEl = document.getElementById('recordedCount');

const kiosk = 'kiosk' in root.dataset; // 教室に置いたカメラの画面か（いちばん上の説明を参照）

const FRAMES_PER_MATCH = 3;  // 平均に使うフレーム数
const RESULT_HOLD = 2500;    // 結果を表示しておく時間（ミリ秒）。この間は次の照合をしない
const SAME_PERSON = 10000;   // 同じ人の「記録済み」を記録欄に何度も出さない時間（ミリ秒）。顔認証のみの受付では、この間は同じ顔を送り直さない
const SAME_FACE = 0.9;       // 顔認証のみの受付で、直前に記録した顔と「同じ人」とみなす類似度（コサイン類似度。照合のしきい値より高くする）
const FACE_WAIT = 15000;     // 入校証をかざしてから、顔認証が終わるのを待つ時間（ミリ秒）
const FACE_TRIES = 3;        // 顔が一致しなかったときに、やり直せる回数
const LOG_KEEP = 180000;     // カメラの画面で、受付の結果を表に出しておく時間（ミリ秒。3分）
const REQUEST_TIMEOUT = 8000; // サーバーの返事を待つ時間（ミリ秒）。これを過ぎたら打ち切る

// 送り直し（間隔を延ばしながら：RETRY_BASE → ×2 → … → RETRY_MAX。少しずらして、カメラがいっせいに送らないようにする）
const INLINE_ATTEMPTS = 2;      // 受付の場で待って送る回数（これでだめなら端末に保存して、あとで送る）
const RETRY_BASE = 1000;        // 最初の送り直しまでの時間（ミリ秒）
const RETRY_MAX_INLINE = 2000;  // 受付の場での送り直しは、この時間（ミリ秒）より長く待たない
const INLINE_WINDOW = INLINE_ATTEMPTS * (REQUEST_TIMEOUT + RETRY_MAX_INLINE); // 受付の場で送っている時間の上限（ミリ秒）
const RETRY_MAX = 60000;        // 送り直しの間隔の上限（ミリ秒）
const FLUSH_INTERVAL = 5000;    // 端末に保存した送信を、送れるか調べる間隔（ミリ秒）
// 端末に保存した送信は、その日のうちだけ送る（サーバーも同じ日の分だけ受け付ける。日付が変わったら「記録されなかった受付」にする）
const FAILED_KEEP = 3 * 24 * 3600 * 1000; // 「記録されなかった受付」を残しておく時間（ミリ秒。先生が一覧を消さなくても、これで消える）
const RETRY_STATUSES = [408, 425, 429, 500, 502, 503, 504]; // 返事があっても送り直す HTTP ステータス
// 端末に保存した送信が、サーバーのエラー（500 など）になったとき（flushOutbox()）
const SERVER_ERROR_LIMIT = 8;  // この回数エラーになっても、サーバーが動いているなら「記録されなかった受付」にする（間隔を延ばしながらなので、およそ5分）
const SERVER_ERROR_STREAK = 3; // 続けて、この件数がエラーになったら、サーバー全体の問題とみなして、しばらく止める
const DELIVERED = ['recorded', 'already']; // あとから送れた受付のうち、出席の記録になったもの（これ以外は「記録されなかった受付」に残す）

// 使い捨ての値と動作の確認
const CHALLENGE_POOL = Math.max(1, Number(root.dataset.challengePool) || 60); // 端末にためておく数（サーバーの checkin.challenge.pool_size）
const CHALLENGE_LOW = Math.min(CHALLENGE_POOL, Math.max(3, Math.floor(CHALLENGE_POOL * 2 / 3))); // 残りがこれより少なくなったら、CHALLENGE_POOL 個までもらい足す
const CHALLENGE_REFILL_ROUNDS = 5; // 1回のもらい足しで、サーバーに何回まで聞くか（1回に batch 個ずつ発行される）
const CHALLENGE_MARGIN = 60000; // 期限までこれ以上（ミリ秒）残っている値だけ使う
// 求めた動作の待ち時間と、できたかの確かめ方は face-actions.js（出席URLの画面と同じ基準）

// 顔認証だけのとき：サーバーの結果ごとの、顔の枠に出す文字と色（r はサーバーの返事。status_label は「出席」か「遅刻」）
const RESULT_VIEW = {
    recorded: { ok: true, label: (s, r) => `${s.name} さん ${r.status_label}` },
    already: { ok: true, label: (s) => `${s.name} さん 記録済み` },
    // 受講者でないときは、名前は返ってこない（入校証の持ち主や、照合で選ばれた別人の名前を出さないため）
    not_enrolled: { ok: false, label: (s, r) => r.hint ?? '受講者ではありません' },
    closed: { ok: false, label: () => '受付時間外' },
    expired: { ok: false, label: () => '時間がたちすぎました' },
    unknown: { ok: false, label: () => '該当者なし' },
    spoof: { ok: false, label: () => '本人を確認できません' },
    replay: { ok: false, label: () => '本人を確認できません' },
    challenge_failed: { ok: false, label: () => 'もう一度お願いします' },
    revised: { ok: false, label: () => '先生が記録を変更済みです' },
    queued: { ok: true, label: () => '端末に保存しました（未送信）' },
};

// 入校証を使うとき：サーバーの結果ごとの、カメラの上（すりガラスの案内）に出す文字
const san = (r) => `${r.student.name} さん`;
const RESULT_NOTICE = {
    recorded: (r) => ({ title: san(r), sub: `${r.status_label}を記録しました`, tone: 'ok' }),
    already: (r) => ({ title: san(r), sub: `記録済みです（${r.status_label}）`, tone: 'ok' }),
    // 受講者でないときは、名前は返ってこない（入校証の持ち主や、照合で選ばれた別人の名前を出さないため）
    //   hint … サーバーが入れる（カメラ：この教室の今の授業の受講者ではありません ／ 先生：この時限のこの授業の受講者ではありません）
    not_enrolled: (r) => ({ title: r.hint ?? 'この授業の受講者ではありません', tone: 'ng' }),
    mismatch: (r) => ({ title: san(r), sub: '顔が一致しませんでした', tone: 'ng' }),
    unknown_card: () => ({ title: '登録されていない入校証です', sub: '管理者に登録を依頼してください', tone: 'ng' }),
    card_inactive: () => ({ title: 'この入校証は使えません', sub: '先生に確認してください', tone: 'ng' }),
    closed: () => ({ title: '受付時間外です' }),
    expired: () => ({ title: '記録しませんでした', sub: '届くまでに時間がたちすぎました。先生に伝えてください', tone: 'ng' }),
    spoof: () => ({ title: '本人を確認できません', sub: '写真や画面ではなく、本人がカメラの前に立ってください', tone: 'ng' }),
    replay: () => ({ title: '本人を確認できません', sub: 'カメラの正面に立って、もう一度お願いします', tone: 'ng' }),
    challenge_failed: (r) => ({ title: 'もう一度お願いします', sub: r.message, tone: 'ng' }),
    revised: () => ({ title: '先生が記録を変更済みです', sub: 'この受付は反映しませんでした', tone: 'ng' }),
    queued: () => ({ title: '端末に保存しました', sub: '通信がつながったら、自動で送ります', tone: 'ok' }),
};

const setStatus = (text) => { statusEl.textContent = text; };

// カメラの上に重ねる、すりガラスの案内（見た目は checkin.blade.php の .camera-notice）
const noticeEl = document.getElementById('notice');
const noticeTitleEl = document.getElementById('noticeTitle');
const noticeSubEl = document.getElementById('noticeSub');

// 案内を出す（null を渡すと消す）
//   title … 大きい文字（例：入校証をかざしてください／山田 太郎 さん）
//   sub   … その下の小さい文字（例：カメラの正面に立ってください）。なくてもよい
//   place … 'top' にすると、上に細く出す（顔が見えるように、顔認証の間に使う）。指定しなければカメラ全体にかぶせる
//   tone  … 結果が 'ok'（うまくいった）か 'ng'（だめだった）か。data-tone に入れるだけ（CSS で色を変えたいときに使える）
function showNotice(notice) {
    noticeEl.hidden = notice === null;
    if (notice === null) return;
    noticeTitleEl.textContent = notice.title; // textContent なので、名前をそのまま入れてよい
    noticeSubEl.textContent = notice.sub ?? '';
    noticeEl.classList.toggle('is-top', notice.place === 'top');
    noticeEl.dataset.tone = notice.tone ?? '';
}

// このブラウザ・このアドレスで入校証リーダーを使えないときは、その理由（使えるなら null）
const readerUnsupported = CardWatcher.unsupportedReason();

// カメラの画面では、受付の状態をサーバー（カメラの行。cameras.checkin_mode・paused_at）に置いておくので、はじめの状態は data-mode・data-paused から読む
let running = root.dataset.paused !== '1'; // 受付中か（一時停止中は照合しない）
let mode = root.dataset.mode ?? 'card_face'; // 受付の方法（card_face／face／card。いちばん上の説明を参照）
let serverOffsetMs = initialServerOffsetMs(); // サーバーの時計 − 端末の時計（ミリ秒）。カメラの画面は lessons を聞くたびに更新する
let lessonsOpen = root.dataset.open !== '0'; // いま受付時間の授業があるか（先生の画面はいつも true。受付時間はサーバーが確かめる）
let idleNotice = null;                // 受付時間の外に、カメラの上に出す案内（カメラの画面だけ）
let cameraError = null;               // カメラや顔認証の準備に失敗したときの理由（そのときは入校証のみで受け付ける）
let touchedIdm = null;                // かざされた入校証の IDm（まだ処理していないもの）
let touchedAt = null;                 // その入校証がかざされた時刻（サーバーの時計に合わせた ISO 8601）
let currentIdm = null;                // いま処理している入校証の IDm
let lastLogged = { id: null, at: 0 }; // 最後に記録欄に出した生徒
let lastFace = null;                  // 顔認証のみの受付で、最後に記録した（記録済みだった）顔 { embedding, label, until }
let challengeEnabled = Boolean(root.dataset.challengesUrl); // サーバーが「使わない」と言ったら false にする

// サーバーの時計に合わせた「今」（ISO 8601）。入校証をかざした瞬間・顔を写し終えた瞬間に呼ぶ
// （送る直前に呼ぶと、顔認証の待ち時間や通信の遅れの分だけ遅い時刻になり、遅刻と判定されることがある）
const serverNowMs = () => Date.now() + serverOffsetMs;
const serverNowIso = () => new Date(serverNowMs()).toISOString();

// 先生の画面：ページを作ったときのサーバー時刻（#face-checkin の data-server-time-ms）から、端末の時計とのずれを決める
//   サーバーがページを作ったのは「要求を送った時刻」と「返事の最初が届いた時刻」の間なので、その中間と比べる
//   （lessons の時計合わせと同じ考え方）
//   使わないとき（0 を返す）：時刻が書かれていない画面（カメラの画面）、測れないブラウザ、
//   ブラウザのキャッシュから出したページ（書かれているサーバー時刻が古い）
function initialServerOffsetMs() {
    const serverMs = Number(root.dataset.serverTimeMs);
    const [nav] = performance.getEntriesByType?.('navigation') ?? [];
    if (!(serverMs > 0) || !nav || nav.transferSize === 0 || !(nav.responseStart > 0)) return 0;

    return Math.round(serverMs - (performance.timeOrigin + (nav.requestStart + nav.responseStart) / 2));
}

// =====================================================================
// 入校証リーダー
// =====================================================================
const watcher = new CardWatcher({
    // 入校証がかざされた（置きっぱなしの間は1回だけ呼ばれる）。ここでは覚えるだけで、処理は loop() がする
    onTouch: (idm) => {
        if (running && mode !== 'face' && idm !== currentIdm) {
            touchedIdm = idm;
            touchedAt = serverNowIso(); // かざした瞬間の時刻（出席・遅刻の判定に使う）
        }
    },
    onState: (state, message) => {
        const label = { idle: '未接続', connecting: '接続中', ready: '接続済み' }[state];
        readerStatusEl.textContent = `入校証リーダー：${label}${state !== 'ready' && message ? `（${message}）` : ''}`;
        readerBtn.disabled = state !== 'idle';
        readerBtn.hidden = state === 'ready'; // つながっている間は、接続のボタンを出さない
    },
});

// =====================================================================
// 顔の検出
// =====================================================================

// 検出して枠線を更新する（エラーでも止まらないようにする）
async function safeAnalyze() {
    try {
        return await analyze(video);
    } catch (e) {
        console.warn(e);
        return { ok: false, reason: '検出でエラーが起きました。' };
    }
}

// 指定した時間、枠線の更新だけを続ける（照合結果の表示中に使う）
async function watch(ms) {
    const until = Date.now() + ms;
    while (Date.now() < until) {
        await safeAnalyze();
        await sleep(100);
    }
}

// 条件の良いフレームを集める（戻り値は analyze() の結果の配列。送るときは toSample() でまとめる）
async function collectFrames() {
    const collected = [];
    for (let i = 0; i < 10 && running && collected.length < FRAMES_PER_MATCH; i++) {
        const r = await safeAnalyze();
        if (r.ok) {
            collected.push(r);
        } else {
            setStatus(r.reason || 'カメラの正面に立ってください。');
            await sleep(150);
        }
    }
    return collected;
}

// 2つの特徴量のコサイン類似度（向きの近さ。1 に近いほど同じ顔）
function cosine(a, b) {
    let dot = 0;
    let na = 0;
    let nb = 0;
    for (let i = 0; i < a.length; i++) {
        dot += a[i] * b[i];
        na += a[i] * a[i];
        nb += b[i] * b[i];
    }
    return na > 0 && nb > 0 ? dot / Math.sqrt(na * nb) : 0;
}

// 集めたフレームを、サーバーに送る形にする
//   embedding … 特徴量の平均 ／ real・live … なりすまし対策の値の、いちばん低いもの（1コマでも怪しければ低くなる）
const toSample = (frames) => ({
    embedding: averageEmbedding(frames.map((f) => f.embedding)),
    real: Math.min(...frames.map((f) => f.spoof.real)),
    live: Math.min(...frames.map((f) => f.spoof.live)),
});

// =====================================================================
// 使い捨ての値と、動作の確認
// =====================================================================

// 残りが CHALLENGE_LOW より少なければ、CHALLENGE_POOL 個になるまでサーバーにもらい足す
//   回線が切れているときは何もしない（次の機会にもらう）
//   返事が届くまでは同じ batch_id で送り直す（サーバーは同じ値を返す。checkin-outbox.js の challengeStore）
//   サーバーが、使っていない値が多すぎて発行できない（reason）と返してきたら、理由を refillProblem に入れて、画面に出す
//   同じ端末で受付の画面を2つ開いていても、同じ値を2つの画面で取り合わないように、もらい足しは1つずつにする
let refilling = null;
let refillFailedAt = 0; // もらえなかった時刻（しばらくは、受付の場で待ってまでもらおうとしない）
let refillProblem = null; // 発行できなかった理由（サーバーの文。もらえたら null に戻す）
const REFILL_RETRY = 30000;
const exclusively = (name, task) => (navigator.locks ? navigator.locks.request(name, task) : task());
function refillChallenges() {
    if (!challengeEnabled || refilling) return refilling;
    refilling = exclusively(`face-checkin-refill:${root.dataset.owner}`, async () => {
        try {
            let usable = await challengeStore.usableCount(serverNowMs(), CHALLENGE_MARGIN);
            if (usable >= CHALLENGE_LOW) return;
            for (let round = 0; round < CHALLENGE_REFILL_ROUNDS && usable < CHALLENGE_POOL; round++) {
                const r = await post(root.dataset.challengesUrl, { batch_id: await challengeStore.pendingBatch() });
                if (r.enabled === false) {
                    challengeEnabled = false; // サーバーの設定で使っていない
                    return;
                }
                const list = r.challenges ?? [];
                await challengeStore.receive(list);
                refillProblem = r.reason ? (r.message ?? '確認用の値をもらえませんでした。') : null;
                if (list.length === 0) {
                    refillFailedAt = Date.now();
                    if (refillProblem) setStatus(refillProblem);
                    return;
                }
                usable += list.length;
            }
        } catch (e) {
            refillFailedAt = Date.now();
            console.warn('使い捨ての値をもらえませんでした', e);
        } finally {
            refilling = null;
        }
    });
    return refilling;
}

// 手元に使い捨ての値がないときに出す文（サーバーの上限に届いているのか、通信を待っているのか）
const noChallengeReason = () => refillProblem ?? '確認用の値がありません。通信がつながるのを待っています。';

// 顔認証1回分の値を取り出す
//   返すもの：{ nonce, action }（使わない設定なら { nonce: null }）。手元になく、もらえもしないときは null
async function takeChallenge() {
    if (!challengeEnabled) return { nonce: null, action: null };
    let challenge = await challengeStore.take(serverNowMs(), CHALLENGE_MARGIN);
    // 手元にない：少し前にもらえなかったばかりなら（回線が切れている）、待たずにあきらめる
    if (!challenge && Date.now() - refillFailedAt > REFILL_RETRY) {
        await refillChallenges();
        if (!challengeEnabled) return { nonce: null, action: null };
        challenge = await challengeStore.take(serverNowMs(), CHALLENGE_MARGIN);
    }
    refillChallenges(); // 次の分を用意しておく（待たない）
    return challenge;
}

// 求めた動作（顔を左右に向ける・うなずく）ができるまで待つ。できたら true
//   角度は analyze() の quality（face-quality.js が求めた yaw・pitch。正面でないときの結果にも入っている）
async function performAction(action, name) {
    const check = ACTION_CHECKS[action];
    if (!check) return false;
    showNotice({ title: name ?? '確認します', sub: check.label, place: 'top' });
    setStatus(check.label);
    const until = Date.now() + ACTION_TIMEOUT;
    while (Date.now() < until && running) {
        const r = await safeAnalyze();
        const q = r.quality;
        if (q && typeof q.yaw === 'number' && typeof q.pitch === 'number' && check.done(q)) return true;
        await sleep(80);
    }
    return false;
}

// 顔を撮って、動作の確認までする（送る中身を返す）
//   返すもの：{ sample, challenge } ／ 顔がうまく写らなかった：null ／ 動作ができなかった・値がない：{ error: '…' }
async function captureFace(name) {
    const collected = await collectFrames();
    if (collected.length < FRAMES_PER_MATCH) return null;
    const sample = toSample(collected);

    const challenge = await takeChallenge();
    if (!challenge) {
        return { error: noChallengeReason() };
    }
    if (challenge.nonce && !(await performAction(challenge.action, name))) {
        return { error: '顔の動きを確認できませんでした。案内のとおりに、ゆっくり動かしてください。' };
    }
    return { sample, challenge };
}

// =====================================================================
// サーバーとのやり取り
// =====================================================================

// サーバーに送る（ログイン切れを見分けられるように、HTTPステータスもエラーに付ける）
//   REQUEST_TIMEOUT を過ぎても返事がなければ打ち切る
//   返事がなかった（通信が切れた・時間切れ）ときのエラーには status を付けない
//   200 でも、中身を読めない（JSON でない・途中で切れた）ときは、返事がなかったのと同じエラーにする
//     成功とみなすと、記録されたかわからないまま、端末に保存した受付を消してしまう
//     サーバーが受け取っていても、同じ request_id で送り直すので、二重には記録されない
//   エラーの返事に Retry-After があれば、エラーの retryAfterMs に入れる（送り直すまでの最短の時間）
//   needsResult … 受付の返事（result が必ず入る）か。入っていなければ、このアプリの返事ではない（プロキシの返した JSON など）
async function post(url, body, { needsResult = false } = {}) {
    const id = body.request_id ?? url; // どの送信か（noteReply()）
    try {
        const data = await request(url, body);
        if (data === null || (needsResult && typeof data.result !== 'string')) {
            throw new Error('サーバーの返事を読み取れませんでした。');
        }
        noteReply(id, true);
        return data;
    } catch (e) {
        if (retriable(e) && e.status !== 429) noteReply(id, false); // 429 は、回数の制限（サーバーは動いている）
        throw e;
    }
}

// 送って、返事の JSON を返す（200 なのに読めなければ null）
async function request(url, body) {
    let res;
    try {
        res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify(body),
            signal: AbortSignal.timeout(REQUEST_TIMEOUT),
        });
    } catch (e) {
        throw new Error(
            e.name === 'TimeoutError' ? 'サーバーの返事がありませんでした（時間切れ）。' : 'サーバーにつながりませんでした。',
            { cause: e },
        );
    }
    // ログインの画面に移された（「ログインできない」設定になった など）→ ログイン切れと同じに扱う
    if (res.redirected) {
        const error = new Error('ログインが切れました。');
        error.status = 401;
        throw error;
    }
    const json = await res.json().catch(() => null);
    const data = json !== null && typeof json === 'object' ? json : null;
    if (!res.ok) {
        const error = new Error(data?.message ?? `通信エラー（${res.status}）`);
        error.status = res.status;
        error.retryAfterMs = retryAfterMs(res);
        throw error;
    }
    return data;
}

// 最近の送信の結果（新しい順。送信ごとに1つ、2つまで）
//   ある受付がエラーになったとき、サーバー全体の問題か、その受付だけの問題かを見分けるのに使う
let lastReplies = [];
function noteReply(id, ok) {
    lastReplies = [{ id, ok }, ...lastReplies.filter((r) => r.id !== id)].slice(0, 2);
}
// この受付のほかの、いちばん新しい送信も失敗しているか（サーバー全体の問題かもしれない。ほかに何も送っていなければ false）
const othersFail = (id) => lastReplies.find((r) => r.id !== id)?.ok === false;

// サーバーが動いているか（この画面をもう一度開けるか。ログインの確認と画面の用意で、データベースも使う）
async function serverIsUp() {
    try {
        const res = await fetch(location.href, { method: 'HEAD', cache: 'no-store', signal: AbortSignal.timeout(REQUEST_TIMEOUT) });
        return res.ok && !res.redirected;
    } catch {
        return false;
    }
}

// 返事の Retry-After（秒数か日時）を、ミリ秒にする（なければ null）
function retryAfterMs(res) {
    const value = res.headers.get('Retry-After');
    if (!value) return null;
    const seconds = Number(value);
    if (Number.isFinite(seconds)) return Math.max(0, seconds * 1000);
    const at = Date.parse(value);
    return Number.isNaN(at) ? null : Math.max(0, at - Date.now());
}

// 次に送るまでの時間（間隔を延ばした時間と、サーバーの Retry-After の長いほう）
const retryDelay = (attempt, error) => Math.max(backoff(attempt), error?.retryAfterMs ?? 0);

// 送り直せば届くかもしれない失敗か（返事がなかった・408・429・5xx）
const retriable = (e) => !e.status || RETRY_STATUSES.includes(e.status) || e.status >= 500;
// ログインのやり直しが必要な失敗（401：ログインしていない／419：ページを開いてから時間がたちすぎた）
const needsLogin = (e) => e.status === 401 || e.status === 419;

// 送り直すまでの時間（attempt 回目。間隔を延ばし、少しずらす）
const backoff = (attempt) => {
    const base = Math.min(RETRY_MAX, RETRY_BASE * 2 ** attempt);
    return Math.round(base * (0.8 + Math.random() * 0.4));
};

// 受付を送る
//   request_id … この受付1回分のキー。送り直しでも同じ値（と同じ captured_at）を送るので、
//                最初の送信がサーバーに届いていても二重に記録されず、返事も「記録しました」になる
//   queue が true（出席を記録する送信）なら、送る前に端末に保存し、INLINE_ATTEMPTS 回でだめなら
//   保存したままにして { result: 'queued' } を返す（あとで flushOutbox() が送る）
//   queue が false（入校証の持ち主を調べるだけ）なら、保存はせず、だめならエラーにする
async function postWithRetry(url, body, { queue = false } = {}) {
    // 受付の場で送っている間は、flushOutbox() が同じ受付を送らないように、次の時刻を先にしておく
    //   day … かざした・写した日（サーバーのタイムゾーン）。この日のうちに送れなければ「記録されなかった受付」にする
    const item = {
        request_id: crypto.randomUUID(),
        url,
        body,
        created_at: Date.now(),
        lead: Math.max(0, serverNowMs() - capturedMs(body)), // かざしてから、ここまでにかかった時間（顔を撮る時間など。sentAtOf() で使う）
        day: dayOf(capturedMs(body)),
        attempts: 0,
        next_at: Date.now() + INLINE_WINDOW,
        page: location.pathname + location.search, // この受付をした画面（ほかの画面に出す「未送信 n 件」のリンク。app.js）
    };
    if (queue) await saveItem(item);

    let lastError = null;
    for (let attempt = 0; attempt < INLINE_ATTEMPTS; attempt++) {
        try {
            const r = await post(url, payloadOf(item), { needsResult: true });
            if (queue) await removeItem(item.request_id);
            return r;
        } catch (e) {
            lastError = e;
            if (!retriable(e)) {
                // ログインのやり直しが必要なときは、保存したまま（ログインし直したあとで送る）
                if (queue && !needsLogin(e)) await removeItem(item.request_id);
                throw e;
            }
            // サーバーが Retry-After で、受付の場で待てるより長く待つように言ってきたら、ここでは送り直さない
            if ((e.retryAfterMs ?? 0) > RETRY_MAX_INLINE) break;
            if (attempt < INLINE_ATTEMPTS - 1) {
                setStatus('通信が不安定です。もう一度送っています…');
                await sleep(Math.min(RETRY_MAX_INLINE, retryDelay(attempt, e)));
            }
        }
    }

    if (!queue) throw lastError;

    item.attempts = INLINE_ATTEMPTS;
    item.next_at = Date.now() + retryDelay(INLINE_ATTEMPTS, lastError);
    await saveItem(item);
    scheduleFlush();
    return {
        result: 'queued',
        message: '通信が不安定なため、この受付を端末に保存しました。つながったら自動で送ります。',
    };
}

// 送る中身の、かざした・写した時刻（ミリ秒。なければ今）
const capturedMs = (body) => {
    const ms = Date.parse(body.captured_at ?? '');
    return Number.isNaN(ms) ? serverNowMs() : ms;
};

// 送る中身（送るたびに、いまの送った時刻を付ける）
const payloadOf = (item) => ({ ...item.body, request_id: item.request_id, sent_at: sentAtOf(item) });

// 送った時刻を、captured_at と同じ時計で表したもの
//   captured_at に、かざしてから送るまでにたった時間（端末の時計どうしの差）を足す
//   いまのサーバーの時刻（serverNowIso()）は使わない：保存したあとで時計のずれ（serverOffsetMs）を測り直していると、
//   captured_at と違う時計になり、たまっていた時間が正しく出ない
const sentAtOf = (item) => new Date(capturedMs(item.body) + (item.lead ?? 0) + Math.max(0, Date.now() - item.created_at)).toISOString();

async function saveItem(item) {
    try {
        await outbox.put(item);
    } catch (e) {
        console.warn('端末に保存できませんでした', e);
    }
    updatePending();
}

async function removeItem(requestId) {
    try {
        await outbox.remove(requestId);
    } catch (e) {
        console.warn(e);
    }
    updatePending();
}

// 「未送信 n 件」「記録されなかった受付 n 件」を出す（0件なら隠す）
let pendingCount = 0; // 未送信の件数（画面を離れるときに、すぐに調べられるように覚えておく）
let loginExpired = false; // ログインが切れた（この画面を開いたままにしても、もう送れない）
async function updatePending() {
    pendingCount = await outbox.count().catch(() => 0);
    if (pendingStatusEl) {
        pendingStatusEl.hidden = pendingCount === 0;
        pendingStatusEl.textContent = kiosk
            ? `未送信 ${pendingCount} 件（通信がつながったら自動で送ります）`
            : `未送信 ${pendingCount} 件（通信がつながったら自動で送ります。この画面を開いたままにしてください）`;
    }
    if (failedStatusEl) {
        const count = await failed.count().catch(() => 0);
        failedStatusEl.hidden = count === 0;
        failedTextEl.textContent = `記録されなかった受付 ${count} 件（回線が切れていた間の受付です。出席一覧で確かめてください）`;
    }
}

// 記録されなかった受付として残す（特徴量・入校証の IDm は残さない。どの受付か・いつか・なぜか だけ）
async function keepFailed(item, result, message) {
    try {
        await failed.put({
            request_id: item.request_id,
            day: item.day,
            kind: item.body.embedding ? 'face' : 'card',
            captured_at: item.body.captured_at ?? null,
            result,
            message: message ?? '',
            failed_at: Date.now(),
        });
    } catch (e) {
        console.warn('記録されなかった受付を残せませんでした', e);
    }
}

// 端末に保存した受付を、古い順に送る（送れたものから消す）
//   まだつながらない（返事がない・読めない）・混み合っている（429・503）ときは、全体を止めて、ほかの分も次の機会にまわす
//   それ以外のサーバーのエラー（500 など）は、その受付だけの問題かもしれないので、後にまわして、次の1件へ進む
//     1件が送れないだけで、後ろの受付が全部止まって、その日のうちに送れなくなるのを防ぐ
//     先にかざした分があとから届いて、出席・遅刻が食い違うときは、サーバーが「要確認」を付ける（RecordAttendance）
//     ・続けて SERVER_ERROR_STREAK 件がエラーになったら、サーバー全体の問題とみなして、全体を止める
//     ・その受付だけが SERVER_ERROR_LIMIT 回エラーになったら「記録されなかった受付」にする
//       データベースが止まっているときのように、ほかの送信もエラーになっている間は数えない。あきらめる前にも、サーバーが
//       動いているか確かめる（serverIsUp()）。サーバーが直れば送れる受付を、あきらめてしまわないように
//   ログインのやり直しが必要なときは、保存したままやめる（ページを読み込み直してから送る）
//   出席の記録にならなかった返事（recorded・already 以外）と、送り直しても届かないエラーは「記録されなかった受付」に残す
//   かざした・写した日のうちに送れなかった分も「記録されなかった受付」にする（サーバーは同じ日の分だけ受け付ける）
let flushing = false;
let flushTimer = null;
let flushPausedUntil = 0; // 全体を止めている間（この時刻まで、端末に保存した受付を送らない）
async function flushOutbox() {
    if (flushing) return;
    flushing = true;
    try {
        const today = dayOf(serverNowMs());
        await failed.prune(Date.now(), FAILED_KEEP);
        const items = (await outbox.all()).sort((a, b) => a.created_at - b.created_at);
        for (const item of items.filter((i) => i.day !== today)) {
            await keepFailed(item, 'expired', '');
            await outbox.remove(item.request_id);
        }
        if (Date.now() < flushPausedUntil) return;

        // いま送ってよいものだけ（後にまわした受付と、受付の場で送っている途中の受付は飛ばす）
        const startedAt = Date.now();
        let streak = 0; // 続けてサーバーのエラーになった件数
        for (const item of items.filter((i) => i.day === today && i.next_at <= startedAt)) {
            try {
                const r = await post(item.url, payloadOf(item), { needsResult: true });
                streak = 0;
                if (!DELIVERED.includes(r.result)) await keepFailed(item, r.result, r.message);
                await outbox.remove(item.request_id);
                reportDelayed(r);
            } catch (e) {
                if (needsLogin(e)) {
                    loginExpired = true;
                    break;
                }
                if (!retriable(e)) {
                    streak = 0;
                    await giveUp(item, e.message);
                    continue;
                }
                item.attempts += 1;
                item.next_at = Date.now() + retryDelay(item.attempts, e);
                if (stopsAll(e)) {
                    flushPausedUntil = item.next_at;
                    await outbox.put(item);
                    break;
                }

                // その受付だけのエラーかもしれない：後にまわして、次の1件へ進む
                streak += 1;
                if (!othersFail(item.request_id)) {
                    item.server_errors = (item.server_errors ?? 0) + 1;
                    if (item.server_errors >= SERVER_ERROR_LIMIT && await serverIsUp()) {
                        await giveUp(item, `サーバーのエラーが続いたため、送れませんでした（${e.message}）。`);
                        continue;
                    }
                }
                await outbox.put(item);
                if (streak >= SERVER_ERROR_STREAK) {
                    flushPausedUntil = item.next_at;
                    break;
                }
            }
        }
    } catch (e) {
        console.warn(e);
    } finally {
        flushing = false;
        updatePending();
        scheduleFlush();
    }
}

// 端末に保存した受付を、全部止めるエラーか（返事がない・読めない・混み合っている）。ほかのサーバーのエラーは、その受付だけを後にまわす
const stopsAll = (e) => !e.status || e.status === 429 || e.status === 503;

// 送るのをあきらめて「記録されなかった受付」に残す
async function giveUp(item, message) {
    await keepFailed(item, 'error', message);
    await outbox.remove(item.request_id);
    reportDelayed({ result: 'error', message });
}

// 記録されなかった受付の一覧（なぜ記録されなかったか）。カメラの画面は生徒も見るので、サーバーの文（名前が入ることがある）は出さない
const FAILED_LABELS = {
    paused: '受付の一時停止中に届きました',
    mode_changed: '受付の方法が変わっていたため、記録されませんでした',
    ready: '入校証の確認だけで、出席は記録されていません（受付の方法が変わっていました）',
    closed: '受付時間外のため、記録されませんでした',
    revised: '先生が記録を変更していたため、反映しませんでした',
    not_enrolled: '受講者ではありませんでした',
    unknown: '本人を確認できませんでした',
    mismatch: '入校証の持ち主の顔と一致しませんでした',
    spoof: '本人を確認できませんでした',
    replay: '本人を確認できませんでした',
    challenge_failed: '確認の値が合いませんでした',
    unknown_card: '登録されていない（または使えない）入校証でした',
    card_inactive: '使えない入校証でした',
    expired: '届くまでに時間がたちすぎたため、記録されませんでした',
    error: '送信できませんでした',
};

async function showFailedList() {
    const entries = await failed.all().catch(() => []);
    failedListEl.replaceChildren(...entries.map((entry) => {
        const li = document.createElement('li');
        const at = entry.captured_at ? new Date(entry.captured_at).toLocaleString('ja-JP') : '時刻不明';
        const kind = entry.kind === 'face' ? '顔認証' : '入校証';
        const label = FAILED_LABELS[entry.result] ?? '記録されませんでした';
        // 先生の画面だけ、サーバーの文も出す（textContent なので、名前などをそのまま入れてよい）
        li.textContent = `${at}（${kind}）：${label}${!kiosk && entry.message ? `　${entry.message}` : ''}`;
        return li;
    }));
    failedDialog.showModal();
}

function scheduleFlush() {
    clearTimeout(flushTimer);
    flushTimer = setTimeout(flushOutbox, FLUSH_INTERVAL);
}

// 入校証の持ち主を調べる（cardOnly が true なら、顔認証をしないで、サーバーがそのまま出席を記録する）
//   capturedAt … 入校証をかざした時刻（入校証のみのときは、この時刻で出席・遅刻が決まる）
//   入校証のみ（記録する）ときだけ、端末に保存して送り直す
const postCard = (idm, cardOnly = false, capturedAt = serverNowIso()) => postWithRetry(root.dataset.cardUrl, {
    idm,
    card_only: cardOnly,
    captured_at: capturedAt,
}, { queue: cardOnly });

// 顔の特徴量を送って、出席を記録する（入校証をかざしたあとなら、その IDm も一緒に送る）
//   sample     … toSample() で作ったもの（特徴量と、なりすまし対策の値）
//   capturedAt … 入校証をかざした時刻（入校証＋顔認証）、または顔を写し終えた時刻（顔認証のみ）
//   challenge  … 使い捨ての値と、終えた動作（使わない設定なら nonce は null）
//   顔が一致せずにやり直すときは、呼ぶたびに新しい request_id になる（やり直しは別の受付として扱う）
const postCheckin = (sample, idm, capturedAt, challenge) => postWithRetry(root.dataset.checkinUrl, {
    model_version: MODEL_VERSION,
    embedding: sample.embedding,
    real: sample.real,
    live: sample.live,
    captured_at: capturedAt,
    ...(idm ? { idm } : {}),
    ...(challenge?.nonce ? { challenge_nonce: challenge.nonce, challenge_action: challenge.action } : {}),
}, { queue: true });

// 受付記録の表に1行追加する（新しいものを上に）
//   delayed … 端末に保存していて、あとから送れた受付の結果
let logTimer = null; // カメラの画面で、受付の結果を消すタイマー
function addLog(r, { delayed = false } = {}) {
    const s = r.student;
    if (!s) return; // 生徒が分からない結果（該当者なし・受講者でない・受付時間外など）は、表に出さない
    // 同じ人が立ち続けているときに「記録済み」が何行も並ばないようにする
    if (!delayed && r.result === 'already' && lastLogged.id === s.id && Date.now() - lastLogged.at < SAME_PERSON) return;
    lastLogged = { id: s.id, at: Date.now() };

    let text = {
        recorded: `${r.status_label}を記録しました`,
        already: `記録済み（${r.status_label}）`,
        mismatch: '入校証の持ち主の顔と一致しませんでした',
        revised: '先生が記録を変更済みのため、反映しませんでした',
    }[r.result] ?? r.message;
    if (r.needs_review) text += '（要確認）';
    if (delayed) text += '（遅れて送信）';
    const cls = ['recorded', 'already'].includes(r.result) ? 'ok' : 'error';

    // カメラの画面：直前の1人だけを出して、3分たったら消す（消したあとは、空の行を1つ残す）
    //   lesson_label … どの授業の記録か（例：ITパスポート対策（1限））。サーバーが入れる
    if (kiosk) {
        logEl.innerHTML = `
            <tr><td>${esc(s.name)}</td><td>${esc(r.lesson_label ?? '')}</td>
            <td class="${cls}">${esc(text)}</td><td>${esc(new Date().toLocaleString('ja-JP'))}</td></tr>`;
        clearTimeout(logTimer);
        logTimer = setTimeout(() => { logEl.innerHTML = '<tr><td></td><td></td><td></td><td></td></tr>'; }, LOG_KEEP);
        return;
    }

    logEl.insertAdjacentHTML('afterbegin', `
        <tr><td>${new Date().toLocaleTimeString()}</td><td>${esc(s.name)}</td>
        <td>${esc(s.class_name)}</td><td class="${cls}">${esc(text)}</td></tr>`);
}

// サーバーの返事を、状態の行・受付記録・記録済みの人数に反映する
function report(r) {
    setStatus(r.message);
    addLog(r);
    if (r.recorded_count !== undefined) recordedCountEl.textContent = r.recorded_count;
    // カメラの画面：受付時間外・一時停止中・方法が変わった と言われたら、画面の状態をサーバーに合わせる
    if (kiosk && ['closed', 'paused', 'mode_changed'].includes(r.result)) refreshLessons();
}

// あとから送れた受付の結果を、受付記録と記録済みの人数に反映する（いまの受付の案内は変えない）
function reportDelayed(r) {
    addLog(r, { delayed: true });
    if (r.recorded_count !== undefined) recordedCountEl.textContent = r.recorded_count;
}

// =====================================================================
// 入校証 → 顔認証 の受付（1人分）
// =====================================================================

// 入校証がかざされるのを待つ（一時停止・受付の方法の切り替え・リーダーの切断・受付時間の終わりで待つのをやめたときは null）
//   待っている間に方法が変わったら、一度抜ける（新しい方法の案内を出し直すため）
//   返すもの：{ idm, capturedAt }（capturedAt はかざした瞬間の時刻）
async function waitTouch() {
    const startMode = mode;
    while (running && lessonsOpen && mode === startMode && watcher.connected) {
        if (touchedIdm) {
            const touch = { idm: touchedIdm, capturedAt: touchedAt ?? serverNowIso() };
            touchedIdm = null;
            touchedAt = null;
            return touch;
        }
        await sleep(100);
    }
    return null;
}

// 結果をしばらく表示しておく（次の入校証がかざされたら、待たずに次へ進む）
async function hold(ms) {
    const until = Date.now() + ms;
    while (Date.now() < until && !touchedIdm) await sleep(100);
}

// 入校証の持ち主（student）の顔かを確かめて、出席を記録する
// 戻り値はサーバーの返事（または端末に保存したときの { result: 'queued' }）。時間内に顔が写らなかったときは null
//   student    … 持ち主（回線が切れていて持ち主を調べられなかったときは null。名前を出さずに顔を撮って保存する）
//   capturedAt … 入校証をかざした時刻。顔認証をやり直しても、この時刻のまま送る
async function verifyFace(student, idm, capturedAt) {
    const name = student ? `${student.name} さん` : '入校証を受け付けました';
    const until = Date.now() + FACE_WAIT;
    let last = null;

    for (let tries = 0; tries < FACE_TRIES && Date.now() < until && running && mode === 'card_face';) {
        // 案内を上に細く出す（顔が見えるように）
        showNotice({ title: name, sub: 'カメラの正面に立ってください', place: 'top' });
        const captured = await captureFace(name);
        if (captured === null) continue; // まだ顔がうまく写っていない

        tries++;
        if (captured.error) {
            last = { result: 'challenge_failed', message: captured.error };
        } else {
            setStatus('照合しています…');
            last = await postCheckin(captured.sample, idm, capturedAt, captured.challenge);
            // 一致しない・本人を確認できない・確認の値が合わないときは、やり直す
            if (!['mismatch', 'spoof', 'replay', 'challenge_failed'].includes(last.result)) return last;
        }

        // 少し待ってからやり直す
        setStatus(last.message);
        const sub = {
            spoof: '本人を確認できません。カメラの正面に立ってください',
            replay: '本人を確認できません。カメラの正面に立ってください',
            challenge_failed: last.message,
        }[last.result] ?? '顔が一致しません。正面を向いてください';
        showNotice({ title: name, sub, tone: 'ng', place: 'top' });
        await watch(1500);
    }
    return last;
}

// リーダーがつながっていないときに、カメラの上に出す案内
function readerNotice() {
    if (readerUnsupported) {
        return { title: 'リーダーを使えません', sub: '「顔認証のみ」に切り替えてください', tone: 'ng' };
    }
    if (watcher.state === 'connecting') return { title: 'リーダーに接続しています…' };
    return { title: 'リーダーを接続してください', sub: '下の「リーダー接続」を押してください' };
}

// 受付の方法ごとに、状態の行に出す案内
function modeStatus() {
    if (mode === 'face') return '顔認証のみで受付中です。1人ずつカメラの正面に立ってください。';
    if (mode === 'card_face') return '受付中です。入校証をリーダーにかざしてください。';
    return cameraError === null
        ? '入校証のみで受付中です（顔認証はしません）。入校証をリーダーにかざしてください。'
        : `カメラを使えないため、入校証のみで受付中です（${cameraError}）。入校証をリーダーにかざしてください。`;
}

async function cardRound() {
    const cardOnly = mode === 'card'; // 入校証のみ（顔認証をしない）か

    // 1. 入校証を待つ（待っている間は顔の検出をしない）
    if (!watcher.connected) {
        showNotice(readerNotice());
        setStatus('入校証リーダーがつながっていません');
        await sleep(300);
        return;
    }
    showNotice({ title: '入校証をかざしてください', sub: cardOnly ? '入校証のみで受付中です（顔認証はしません）' : null });
    setStatus(modeStatus());
    const touch = await waitTouch();
    if (!touch) return;
    const { idm, capturedAt } = touch; // capturedAt … かざした瞬間の時刻（このあと送るどの通信にも、この時刻を使う）

    currentIdm = idm;
    try {
        // 2. 入校証の持ち主を調べる（入校証のみのときは、サーバーがそのまま出席を記録して、結果を返す）
        setStatus(cardOnly ? '出席を記録しています…' : '入校証を確認しています…');
        let r;
        try {
            r = await postCard(idm, cardOnly, capturedAt);
        } catch (e) {
            // 入校証＋顔認証で、回線が切れていて持ち主を調べられない：顔を撮って、IDm と一緒に端末に保存する
            if (cardOnly || !retriable(e)) throw e;
            setStatus('通信が不安定です。顔を撮って、端末に保存します。');
            r = { result: 'ready', student: null };
        }

        // 3. 持ち主が分かったら（または調べられなかったら）、顔認証をする（入校証のみのときは ready は返ってこない）
        if (r.result === 'ready') {
            const student = r.student;
            if (student) setStatus(r.message);
            r = await verifyFace(student, idm, capturedAt);
            if (r === null) {
                const title = student ? `${student.name} さん` : '入校証を受け付けました';
                showNotice({ title, sub: '顔を確認できませんでした。もう一度かざしてください', tone: 'ng' });
                setStatus('顔を確認できませんでした。もう一度、入校証をかざしてください。');
                await hold(RESULT_HOLD);
                return;
            }
        }

        // 4. 結果を表示する
        const notice = RESULT_NOTICE[r.result];
        showNotice(notice ? safeNotice(notice, r) : { title: r.message, tone: 'ng' });
        report(r);
        await hold(RESULT_HOLD);
    } finally {
        currentIdm = null;
    }
}

// 結果の案内を作る（生徒の名前を使う案内で、生徒が分からないときは、サーバーの文をそのまま出す）
function safeNotice(notice, r) {
    try {
        return notice(r);
    } catch {
        return { title: r.message, tone: 'ng' };
    }
}

// =====================================================================
// 顔認証だけの受付（1回分）
// =====================================================================
async function faceRound() {
    showNotice(null); // 案内は出さない（顔の枠だけ）
    const collected = await collectFrames();
    if (collected.length < FRAMES_PER_MATCH) return;
    const capturedAt = serverNowIso(); // 顔を写し終えた瞬間の時刻
    const sample = toSample(collected);

    // 直前に記録した（記録済みだった）生徒がまだ写っているなら、SAME_PERSON の間は送らない
    // （カメラの前に立ち続けても、照合と照合ログを数秒ごとに増やさない。枠の表示だけ続ける）
    if (lastFace && Date.now() < lastFace.until && cosine(sample.embedding, lastFace.embedding) >= SAME_FACE) {
        showLabel(lastFace.label, true, RESULT_HOLD);
        await watch(RESULT_HOLD);
        return;
    }

    // 使い捨ての値と、求めた動作（顔を写し終えたあとに確かめる）
    const challenge = await takeChallenge();
    if (!challenge) {
        setStatus(noChallengeReason());
        showLabel(refillProblem ? '顔認証を使えません' : '通信を待っています', false, RESULT_HOLD);
        await watch(RESULT_HOLD);
        return;
    }
    if (challenge.nonce && !(await performAction(challenge.action, null))) {
        showNotice(null);
        setStatus('顔の動きを確認できませんでした。案内のとおりに、ゆっくり動かしてください。');
        showLabel('もう一度お願いします', false, RESULT_HOLD);
        await watch(RESULT_HOLD);
        return;
    }
    showNotice(null);

    setStatus('照合しています…');
    const r = await postCheckin(sample, null, capturedAt, challenge);
    const view = RESULT_VIEW[r.result] ?? RESULT_VIEW.unknown;
    // 照合した顔の枠に結果を表示する（fillText は HTML ではないのでエスケープ不要）
    showLabel(view.label(r.student ?? {}, r), view.ok, RESULT_HOLD);
    report(r);
    // 記録した・記録済み・端末に保存したなら、この顔を SAME_PERSON の間だけ覚えておく
    if (['recorded', 'already', 'queued'].includes(r.result)) {
        lastFace = {
            embedding: sample.embedding,
            label: r.student ? RESULT_VIEW.already.label(r.student) : RESULT_VIEW.queued.label(),
            until: Date.now() + SAME_PERSON,
        };
    }
    await watch(RESULT_HOLD);
}

async function loop() {
    for (; ;) {
        if (!running) {
            showNotice({ title: '受付を一時停止しています' });
            await sleep(300);
            continue;
        }
        // カメラの画面：この教室の受付時間の外は、受け付けない（次の授業を案内する）
        if (!lessonsOpen) {
            showNotice(idleNotice ?? { title: '受付時間外です' });
            setStatus('受付時間外です。');
            touchedIdm = null;
            await sleep(300);
            continue;
        }
        // カメラの画面：カメラが使えないときは、先生が「入校証のみ」に切り替えるまで受け付けない
        //（先生の画面は、カメラが使えないと自動で「入校証のみ」になるので、ここには来ない）
        if (cameraError !== null && mode !== 'card') {
            showNotice({ title: 'カメラを使えません', sub: '先生に連絡してください', tone: 'ng' });
            setStatus(`カメラを使えません（${cameraError}）。「入校証のみ」に切り替えると、入校証だけで受け付けます。`);
            await sleep(300);
            continue;
        }

        try {
            await (mode === 'face' ? faceRound() : cardRound());
        } catch (e) {
            if (needsLogin(e)) {
                // 401：ログインしていない／419：ページを開いてから時間がたちすぎた
                // 端末に保存した受付は消さない（読み込み直して、ログインし直したあとで送る）
                loginExpired = true;
                setStatus('ログインの有効期限が切れました。ページを再読み込みして、もう一度ログインしてください。');
                showNotice({ title: 'ページを再読み込みしてください', sub: 'ログインの有効期限が切れました', tone: 'ng' });
                running = false;
                toggleBtn.disabled = true;
                faceOnlyBtn.disabled = true;
                cardOnlyBtn.disabled = true;
                // カメラの画面は、そばに人がいないので、10秒後に自動で読み込み直す（ログインが切れていればログインの画面になる）
                if (kiosk) setTimeout(() => location.reload(), 10000);
                return;
            }
            setStatus('エラー：' + e.message);
            if (mode !== 'face') showNotice({ title: 'エラーが起きました', sub: 'もう一度かざしてください', tone: 'ng' });
            // 入校証のみのときはカメラを使わない（カメラが使えないこともある）ので、顔の枠の更新はしないで待つ
            await (mode === 'card' ? hold(RESULT_HOLD) : watch(RESULT_HOLD));
        }
    }
}

// =====================================================================
// ボタン
// =====================================================================

// 受付の一時停止・再開
function toggle() {
    setRunning(!running);
}

function setRunning(next) {
    running = next;
    touchedIdm = null;
    toggleBtn.textContent = running ? '受付を一時停止' : '受付を再開';
    setStatus(running ? '受付を再開しました。' : '受付を一時停止しています。');
}

// 受付の方法を切り替える
//   「顔認証のみ」「入校証のみ」のボタンは、押すとその方法になり、もう一度押すと入校証＋顔認証（ふだんの受付）に戻る
//   ボタンの文字は「押すとどうなるか」にする
function setMode(next) {
    mode = next;
    touchedIdm = null;
    faceOnlyBtn.textContent = mode === 'face' ? '入校証＋顔認証' : '顔認証のみ';
    cardOnlyBtn.textContent = mode === 'card' ? '入校証＋顔認証' : '入校証のみ';
    if (running) setStatus(modeStatus());
}

// =====================================================================
// カメラの画面だけ：パスワードを聞く画面と、いまの授業
// =====================================================================
const unlockDialog = document.getElementById('unlockDialog');
const unlockForm = document.getElementById('unlockForm');
const unlockTitleEl = document.getElementById('unlockTitle');
const unlockLoginIdEl = document.getElementById('unlockLoginId');
const unlockPasswordEl = document.getElementById('unlockPassword');
const unlockErrorEl = document.getElementById('unlockError');
const unlockSubmitBtn = document.getElementById('unlockSubmit');
const lessonTitleEl = document.getElementById('lessonTitle');

// パスワードが合ったときにすること（サーバーの camera.mode の action、または logout）と、画面の見出し
const UNLOCK_TITLES = {
    pause: '受付を一時停止します',
    resume: '受付を再開します',
    card_face: '「入校証＋顔認証」に戻します',
    face: '「顔認証のみ」に切り替えます',
    card: '「入校証のみ」に切り替えます',
    logout: 'ログアウトします',
};
let unlockAction = null;
let logoutWarned = false; // 未送信の受付があることを、ログアウトの前に一度知らせたか

// パスワードを聞く画面を開く
function askPassword(action) {
    unlockAction = action;
    logoutWarned = false;
    unlockTitleEl.textContent = UNLOCK_TITLES[action];
    unlockErrorEl.textContent = '';
    unlockForm.reset();
    unlockDialog.showModal();
    unlockLoginIdEl.focus();
}

// パスワードを送る（確かめるのはサーバー。合っていれば、受付の状態が返ってくる）
async function unlock(e) {
    e.preventDefault();
    unlockSubmitBtn.disabled = true;
    unlockErrorEl.textContent = '';
    const body = { login_id: unlockLoginIdEl.value, password: unlockPasswordEl.value };
    try {
        if (unlockAction === 'logout') {
            // 未送信の受付があれば、一度だけ知らせる（ログアウトすると、端末に保存した分を消すので、もう送れない）
            const pending = await outbox.count().catch(() => 0);
            if (pending > 0 && !logoutWarned) {
                logoutWarned = true;
                unlockErrorEl.textContent = `未送信の受付が ${pending} 件あります。ログアウトすると送れなくなります。それでもログアウトするときは、もう一度「OK」を押してください。`;
                return;
            }
            const r = await post(root.dataset.logoutUrl, body);
            // このカメラの分（未送信の受付・使い捨ての値・記録されなかった受付・鍵）を消してから、ログインの画面へ
            await deleteCheckinStore(root.dataset.owner);
            location.href = r.redirect;
            return;
        }
        applyState(await post(root.dataset.modeUrl, { ...body, action: unlockAction }));
        unlockDialog.close();
    } catch (err) {
        // ページを開いてから時間がたちすぎた・ログインが切れた → 読み込み直す
        if (needsLogin(err)) {
            location.reload();
            return;
        }
        unlockErrorEl.textContent = err.message; // 例：ログインIDまたはパスワードが違います。
        unlockPasswordEl.value = '';
        unlockPasswordEl.focus();
    } finally {
        unlockSubmitBtn.disabled = false;
    }
}

// サーバーの受付の状態（mode・paused）に、画面を合わせる
function applyState(state) {
    if (state.paused === running) setRunning(!state.paused);
    if (state.mode !== mode) setMode(state.mode);
}

// 画面の上の授業を書き換える（camera/match.blade.php の <h1> の中と同じ形にする）
function renderLessons(lessons) {
    lessonTitleEl.replaceChildren(...lessons.map(({ title, sub }) => {
        const lesson = document.createElement('span');
        lesson.className = 'lesson';
        const name = document.createElement('span');
        name.className = 'lesson-name';
        name.textContent = title; // textContent なので、授業名をそのまま入れてよい
        const time = document.createElement('span');
        time.textContent = sub;
        lesson.append(name, time);
        return lesson;
    }));
}

// いまの授業と受付の状態を、サーバーに聞く
// 次に表示が変わる時刻（受付が始まる・遅刻になる・受付が終わる）に、もう一度聞く（長くても1分ごと。ログインが切れないようにもなる）
let refreshTimer = null;
async function refreshLessons() {
    clearTimeout(refreshTimer);
    let wait = 10000; // うまくいかなかったら10秒後にもう一度
    try {
        const sentAt = Date.now();
        const res = await fetch(root.dataset.lessonsUrl, {
            headers: { Accept: 'application/json' },
            signal: AbortSignal.timeout(REQUEST_TIMEOUT), // 返事がないまま止まって、次の読み込みが予約されなくなるのを防ぐ
        });
        // ログインが切れた（ログインの画面に移された）→ 読み込み直して、ログインの画面を出す
        if (res.status === 401 || res.redirected) {
            location.reload();
            return;
        }
        if (!res.ok) throw new Error(`通信エラー（${res.status}）`);
        const data = await res.json();
        noteReply(root.dataset.lessonsUrl, true);
        // 画面のファイル（JS・CSS）が新しくなっていたら（デプロイしたあと）、読み込み直して新しい画面にする
        //   入校証を処理している途中は待つ（次の読み込みのときにもう一度調べる）。端末に保存した受付は、読み込み直しても残る
        if (data.asset_version && root.dataset.assetVersion && data.asset_version !== root.dataset.assetVersion && currentIdm === null && !unlockDialog.open) {
            location.reload();
            return;
        }
        if (typeof data.server_time_ms === 'number') {
            serverOffsetMs = data.server_time_ms - Math.round((sentAt + Date.now()) / 2);
        }
        renderLessons(data.lessons);
        lessonsOpen = data.open;
        idleNotice = data.open ? null : { title: '受付時間外です', sub: data.lessons[0]?.sub };
        applyState(data);
        wait = data.refresh_in * 1000 + 500; // 分が変わって少したってから
        flushOutbox();     // つながっているので、保存した受付を送る
        refillChallenges(); // 使い捨ての値も足しておく
    } catch (e) {
        noteReply(root.dataset.lessonsUrl, false);
        console.warn(e);
    }
    refreshTimer = setTimeout(refreshLessons, wait);
}

// ボタンの文字を、いまの状態に合わせる（ボタンの文字は「押すとどうなるか」）
function updateButtons() {
    toggleBtn.textContent = running ? '受付を一時停止' : '受付を再開';
    faceOnlyBtn.textContent = mode === 'face' ? '入校証＋顔認証' : '顔認証のみ';
    cardOnlyBtn.textContent = mode === 'card' ? '入校証＋顔認証' : '入校証のみ';
}

async function main() {
    // 記録されなかった受付の一覧（先生の画面だけ「一覧を消す」を出す。どちらの画面も、3日たつと自動で消える。FAILED_KEEP）
    if (failedStatusEl) {
        document.getElementById('failedShow').addEventListener('click', showFailedList);
        document.getElementById('failedClose').addEventListener('click', () => failedDialog.close());
        const clearBtn = document.getElementById('failedClear');
        clearBtn.hidden = kiosk;
        clearBtn.addEventListener('click', async () => {
            await failed.clear().catch(() => { });
            failedDialog.close();
            updatePending();
        });
    }

    // 先生の画面：未送信の受付が残ったまま離れようとしたら、ブラウザの確かめる画面を出す（送れるのは、この画面を開いている間だけ）
    //   カメラの画面では出さない（そばに人がいないので、自動の読み込み直しが止まってしまう。読み込み直しても、同じ画面から続きを送る）
    //   ログアウトのとき（app.js が、消してよいか確かめたあと）と、ログインが切れて読み込み直すときも出さない
    if (!kiosk) {
        window.addEventListener('beforeunload', (event) => {
            const loggingOut = document.querySelector('form[data-checkin-owner][data-cleared="1"]') !== null;
            if (pendingCount > 0 && !loggingOut && !loginExpired) event.preventDefault();
        });
    }

    // 端末に残っている受付（前に開いていたときの分）を数えて、送り始める
    updatePending();
    flushOutbox();
    window.addEventListener('online', () => {
        flushOutbox();
        refillChallenges();
    });

    try {
        await init(setStatus);
        await startCamera(video, setStatus);
        attachOverlay(video, overlayCanvas);
        await warmupDetection(video, setStatus);
    } catch (e) {
        console.error(e);
        // カメラや顔認証の準備ができなくても、入校証リーダーを使えるなら「入校証のみ」で受け付ける
        if (readerUnsupported) {
            setStatus('初期化に失敗しました：' + e.message);
            return;
        }
        cameraError = e.message || 'カメラを準備できませんでした';
    }

    // 顔認証で使う使い捨ての値を、先にもらっておく（回線が切れても顔認証を続けられるように。待たずに次へ進む）
    if (cameraError === null) refillChallenges();

    // 入校証リーダー：前に許可したリーダーが挿さっていれば、すぐにつなぐ
    if (readerUnsupported) {
        readerStatusEl.textContent = `入校証リーダー：使えません（${readerUnsupported}）`;
    } else {
        readerBtn.disabled = false;
        readerBtn.addEventListener('click', () => watcher.connect()); // 機器を選ぶ画面は、ボタン操作からしか出せない
        watcher.connect({ ask: false });
    }

    toggleBtn.disabled = false;
    if (cameraError === null) {
        faceOnlyBtn.disabled = false;
        cardOnlyBtn.disabled = Boolean(readerUnsupported); // リーダーを使えないブラウザでは、入校証のみにはできない
    } else if (kiosk) {
        // カメラの画面：自動では「入校証のみ」にしない（入校証だけだと、ほかの人の入校証でも記録できてしまうため）
        // 先生がパスワードを入れて「入校証のみ」に切り替えたら、入校証だけで受け付ける
        faceOnlyBtn.hidden = true;
        cardOnlyBtn.disabled = false;
    } else {
        // カメラが使えないので、入校証のみで受け付ける（ほかの方法には切り替えられないので、ボタンは隠す）
        setMode('card');
        faceOnlyBtn.hidden = true;
        cardOnlyBtn.hidden = true;
    }
    if (kiosk) {
        updateButtons();
        await refreshLessons(); // いまの授業を聞いてから受付を始める（このあとは自動で聞き直す）
    }
    loop();
}

// ボタンを押したとき：カメラの画面は、パスワードを聞いてから（サーバーで切り替える）。先生の画面は、すぐに切り替える
function press(action, change) {
    if (kiosk) {
        askPassword(action);
    } else {
        change();
    }
}

toggleBtn.addEventListener('click', () => press(running ? 'pause' : 'resume', toggle));
faceOnlyBtn.addEventListener('click', () => {
    const next = mode === 'face' ? 'card_face' : 'face';
    press(next, () => setMode(next));
});
cardOnlyBtn.addEventListener('click', () => {
    const next = mode === 'card' ? 'card_face' : 'card';
    press(next, () => setMode(next));
});
if (kiosk) {
    // ログアウトは、受付の準備ができる前でも押せるようにする
    document.getElementById('logoutBtn').addEventListener('click', () => askPassword('logout'));
    document.getElementById('unlockCancel').addEventListener('click', () => unlockDialog.close());
    unlockForm.addEventListener('submit', unlock);
    unlockDialog.addEventListener('close', () => unlockForm.reset()); // 入れたパスワードを画面に残さない
}
main();