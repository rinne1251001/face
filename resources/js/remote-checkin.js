// 出席URLの画面（resources/views/remote/checkin.blade.php。生徒が自分の端末で開く。RemoteCheckinController）
//
// 流れ
//   1. 画面を開いたら、学籍番号とキーワードの入力（dialog）を開く。顔認証の AI モデルは、そのあいだに読み込んでおく
//   2. 送ると、サーバーが受付時間・学籍番号とキーワード・受講者か・記録済みかを確かめる（identify）
//      合っていれば、使い捨ての値と、求める動作（顔を左右に向ける・うなずく）が1つ返る（challenge_nonce・challenge_action）
//      名前と出欠の種類は、まだ返らない（記録済みでも「記録済みです」だけ）
//   3. カメラを起動して顔を撮り、求められた動作を確かめてから、顔の特徴量を送る（checkin）
//      サーバーは、学籍番号の生徒の顔とだけ比べる。一致したら「出席」で記録して、名前を返す
//   4. 一致しなかった・動作を確かめられなかったときは「カメラで照合」でやり直す（使い捨ての値は、学籍番号から取り直す）
//      FACE_TRIES 回だめなら、学籍番号から入れ直してもらう
//
// 教室のカメラ・先生の受付（face-checkin.js）と違って、端末に受付をためておく仕組みはない（その場で送れなければ、やり直してもらう）
// 時刻もサーバーで決める（端末の時計は送らない）
// 端末ID：このブラウザに持たせる乱数（localStorage）。顔認証と一緒に送る（device_id）
//   サーバーは、同じ出席URLで同じ端末から何人も記録したら、先生の出席一覧に「要確認」を付ける（友達のスマホで代わりに記録する、を見つける）
//   保存できないブラウザ（プライベートモードなど）では、画面を開いている間だけの値になる
import {
    init, startCamera, warmupDetection, attachOverlay, analyze, averageEmbedding, sleep, MODEL_VERSION,
} from './face-engine.js';
import { ACTION_TIMEOUT, ACTION_CHECKS } from './face-actions.js';

window.faceAppStarted = true;

const root = document.getElementById('remote-checkin');
const statusEl = document.getElementById('status');
const video = document.getElementById('video');
const overlayCanvas = document.getElementById('overlay');
const noticeEl = document.getElementById('notice');
const noticeTitleEl = document.getElementById('noticeTitle');
const noticeSubEl = document.getElementById('noticeSub');
const startBtn = document.getElementById('startBtn');
const identifyBtn = document.getElementById('identifyBtn');
const dialog = document.getElementById('identifyDialog');
const form = document.getElementById('identifyForm');
const submitBtn = document.getElementById('identifySubmit');
const studentNumberInput = document.getElementById('student_number');
const keywordInput = document.getElementById('keyword');
const fieldErrors = {
    student_number: document.getElementById('studentNumberError'),
    keyword: document.getElementById('keywordError'),
};
const formErrorEl = document.getElementById('identifyError');

const FRAMES_PER_MATCH = 3;   // 平均に使うフレーム数
const FRAME_ATTEMPTS = 40;    // 条件のよいフレームを探す回数（およそ 6 秒）
const FACE_TRIES = 3;         // 顔認証をやり直せる回数（これを超えたら、学籍番号から入れ直す）
const REQUEST_TIMEOUT = 15000; // サーバーの返事を待つ時間（ミリ秒。自宅の回線でも待てるように、教室より長め）
const SEND_ATTEMPTS = 2;      // 顔認証の送信が通信エラーになったとき、同じ request_id で送る回数（再送はサーバーが二重に記録しない）

const DEVICE_KEY = 'rollin.remote-device-id'; // 端末ID を入れておく localStorage の名前

const setStatus = (text) => { statusEl.textContent = text; };

// カメラの上に重ねる案内（null を渡すと消す。place: 'top' なら上に細く出して、顔が見えるようにする）
function showNotice(notice) {
    noticeEl.hidden = notice === null;
    if (notice === null) return;
    noticeTitleEl.textContent = notice.title; // textContent なので、名前をそのまま入れてよい
    noticeSubEl.textContent = notice.sub ?? '';
    noticeEl.classList.toggle('is-top', notice.place === 'top');
    noticeEl.dataset.tone = notice.tone ?? '';
}

let identity = null;   // 学籍番号とキーワード（合ったもの。使い捨ての値を取り直すときに、もう一度送る）
let challenge = null;  // いま使える使い捨ての値と動作 { nonce, action }（使わない設定なら null）
let tries = 0;         // 顔認証をやり直した回数
let busy = false;      // 顔認証の途中か
let finished = false;  // 記録できた（これ以上は何もしない）

// =====================================================================
// サーバーとのやり取り
// =====================================================================

// 送る。返事の JSON（result・message）を返す。HTTP のエラーは、画面に出せる文の Error にする
//   422（入力のチェック）のときは、項目ごとの文を error.fields に入れる
//   200 でも、中身を読めない・result がない（本文の途中で回線が切れた・フィルターやプロキシが返した画面 など）ときは、
//   返事がなかったのと同じ通信エラーにする（顔認証は sendCheckin() が、同じ request_id で送り直す）
async function post(url, body) {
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
        const error = new Error(e.name === 'TimeoutError'
            ? 'サーバーの返事がありませんでした。通信を確かめて、もう一度お願いします。'
            : 'サーバーにつながりませんでした。通信を確かめて、もう一度お願いします。', { cause: e });
        error.network = true;
        throw error;
    }
    const data = await res.json().catch(() => null) ?? {};
    if (res.ok) {
        if (typeof data.result === 'string') return data;
        const error = new Error('サーバーの返事を読み取れませんでした。通信を確かめて、もう一度お願いします。');
        error.network = true;
        throw error;
    }

    const messages = {
        419: '画面を開いてから時間がたちました。ページを再読み込みしてください。',
        429: '混み合っています。少し待ってから、もう一度お願いします。',
    };
    const error = new Error(messages[res.status] ?? data.message ?? `通信エラー（${res.status}）`);
    error.status = res.status;
    error.fields = res.status === 422 ? (data.errors ?? {}) : {};
    throw error;
}

// 送り直しを見分けるキー（UUID）。crypto.randomUUID が使えない古いブラウザでも作れるようにする
function uuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

// このブラウザの端末ID（なければ作って保存する。保存できなければ、画面を開いている間だけの値）
let fallbackDeviceId = null;
function deviceId() {
    try {
        let id = localStorage.getItem(DEVICE_KEY);
        if (!id) {
            id = uuid();
            localStorage.setItem(DEVICE_KEY, id);
        }
        return id;
    } catch {
        fallbackDeviceId ??= uuid();
        return fallbackDeviceId;
    }
}

// =====================================================================
// カメラと顔認証の準備（1回だけ。失敗したら、次に呼んだときにやり直す）
// =====================================================================

let modelsReady = null;
function prepareModels() {
    modelsReady ??= init(() => { }).catch((e) => {
        modelsReady = null;
        throw e;
    });
    return modelsReady;
}

let cameraReady = null;
function prepareCamera() {
    cameraReady ??= (async () => {
        setStatus('顔認証の準備をしています…（はじめは時間がかかることがあります）');
        await prepareModels();
        await startCamera(video, setStatus);
        attachOverlay(video, overlayCanvas);
        await warmupDetection(video, setStatus);
    })().catch((e) => {
        cameraReady = null;
        throw e;
    });
    return cameraReady;
}

function stopCamera() {
    video.srcObject?.getTracks().forEach((track) => track.stop());
}

// 検出して枠線を更新する（エラーでも止まらないようにする）
async function safeAnalyze() {
    try {
        return await analyze(video);
    } catch (e) {
        console.warn(e);
        return { ok: false, reason: '顔を検出できませんでした。' };
    }
}

// 条件のよいフレームを集めて、送る形にする（集まらなければ null）
//   embedding … 特徴量の平均 ／ real・live … なりすまし対策の値の、いちばん低いもの
async function captureSample() {
    const frames = [];
    for (let i = 0; i < FRAME_ATTEMPTS && frames.length < FRAMES_PER_MATCH; i++) {
        const r = await safeAnalyze();
        if (r.ok) {
            frames.push(r);
        } else {
            setStatus(r.reason || 'カメラの正面に顔を向けてください。');
            await sleep(150);
        }
    }
    if (frames.length < FRAMES_PER_MATCH) return null;
    return {
        embedding: averageEmbedding(frames.map((f) => f.embedding)),
        real: Math.min(...frames.map((f) => f.spoof.real)),
        live: Math.min(...frames.map((f) => f.spoof.live)),
    };
}

// 求めた動作（顔を左右に向ける・うなずく）ができるまで待つ。できたら true
async function performAction(action) {
    const check = ACTION_CHECKS[action];
    if (!check) return false;
    showNotice({ title: '確認します', sub: check.label, place: 'top' });
    setStatus(check.label);
    const until = Date.now() + ACTION_TIMEOUT;
    while (Date.now() < until) {
        const q = (await safeAnalyze()).quality;
        if (q && typeof q.yaw === 'number' && typeof q.pitch === 'number' && check.done(q)) return true;
        await sleep(80);
    }
    return false;
}

// =====================================================================
// 1. 学籍番号とキーワード
// =====================================================================

function clearErrors() {
    Object.values(fieldErrors).forEach((el) => { el.textContent = ''; });
    formErrorEl.textContent = '';
}

function openIdentify(message = '') {
    identity = null;
    challenge = null;
    tries = 0;
    startBtn.disabled = true;
    identifyBtn.hidden = true;
    clearErrors();
    formErrorEl.textContent = message;
    if (!dialog.open) dialog.showModal();
    studentNumberInput.focus();
}

// 学籍番号とキーワードを送る。顔認証へ進めるなら true（使い捨ての値を challenge に入れる）
//   silent … やり直しのために、合った学籍番号とキーワードで使い捨ての値を取り直すとき（入力の画面は出さない）
async function identify(values, { silent = false } = {}) {
    const r = await post(root.dataset.identifyUrl, values);
    if (r.result === 'ready') {
        identity = values;
        challenge = r.challenge_nonce ? { nonce: r.challenge_nonce, action: r.challenge_action } : null;
        return true;
    }

    if (silent) {
        openIdentify(r.message);
        return false;
    }
    // 学籍番号かキーワードが違う・受講者でない（invalid。どれかはサーバーが教えない）・受付時間外・授業がない・
    // 顔写真が登録されていない（no_face）・混み合っている（busy）など（記録済みかは、顔が一致したあとの返事 already でわかる）
    formErrorEl.textContent = r.message;
    return false;
}

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    clearErrors();

    const values = { student_number: studentNumberInput.value.trim(), keyword: keywordInput.value };
    if (values.student_number === '') fieldErrors.student_number.textContent = '学籍番号を入れてください。';
    if (values.keyword.trim() === '') fieldErrors.keyword.textContent = 'キーワードを入れてください。';
    if (values.student_number === '' || values.keyword.trim() === '') return;

    submitBtn.disabled = true;
    try {
        if (!(await identify(values))) return;
        dialog.close();
        identifyBtn.hidden = false;
        await prepareCamera();
        await checkFace();
    } catch (e) {
        console.error(e);
        for (const [name, messages] of Object.entries(e.fields ?? {})) {
            if (fieldErrors[name]) fieldErrors[name].textContent = messages[0];
        }
        if (dialog.open) {
            if (Object.keys(e.fields ?? {}).length === 0) formErrorEl.textContent = e.message;
        } else {
            setStatus(e.message);
            startBtn.disabled = identity === null;
        }
    } finally {
        submitBtn.disabled = false;
    }
});

// Esc で閉じない（閉じると、何もできない画面になるため）
dialog.addEventListener('cancel', (event) => event.preventDefault());

// =====================================================================
// 2. 顔認証
// =====================================================================

// 記録できた・記録済みだった：案内を出して、カメラを止める
function finish(notice, message) {
    finished = true;
    showNotice(notice);
    setStatus(message);
    startBtn.disabled = true;
    startBtn.hidden = true;
    identifyBtn.hidden = true;
    stopCamera();
}

// 顔を撮って送る（1回分）。やり直せるときは「カメラで照合」を押せるようにする
async function checkFace() {
    if (busy || finished || identity === null) return;
    busy = true;
    startBtn.disabled = true;
    try {
        // 使い捨ての値は1回の照合で使い切るので、やり直しのときは学籍番号から取り直す
        if (challenge === undefined) {
            if (!(await identify(identity, { silent: true }))) return;
        }

        showNotice({ title: 'カメラの正面を向いてください', sub: '顔全体が枠に入るようにしてください', place: 'top' });
        setStatus('顔を確かめています…');
        const sample = await captureSample();
        if (sample === null) {
            retry('顔がうまく写りませんでした。明るい場所で、カメラの正面を向いてから「カメラで照合」を押してください。');
            return;
        }
        if (challenge && !(await performAction(challenge.action))) {
            retry('顔の動きを確かめられませんでした。案内のとおりにゆっくり動かしてから、もう一度「カメラで照合」を押してください。');
            return;
        }

        showNotice({ title: '照合しています…', place: 'top' });
        setStatus('サーバーで照合しています…');
        const body = {
            model_version: MODEL_VERSION,
            embedding: sample.embedding,
            real: sample.real,
            live: sample.live,
            request_id: uuid(),
            challenge_nonce: challenge?.nonce ?? null,
            challenge_action: challenge?.action ?? null,
            device_id: deviceId(),
        };
        const r = await sendCheckin(body);
        challenge = undefined; // 送ったら、使い捨ての値は使ったことになる
        handleResult(r);
    } catch (e) {
        console.error(e);
        challenge = undefined;
        retry(e.message);
    } finally {
        busy = false;
    }
}

// 通信エラーのときだけ、同じ request_id で送り直す（サーバーが受け取っていても、二重には記録されない）
async function sendCheckin(body) {
    for (let attempt = 1; ; attempt++) {
        try {
            return await post(root.dataset.checkinUrl, body);
        } catch (e) {
            if (!e.network || attempt >= SEND_ATTEMPTS) throw e;
            await sleep(1000);
        }
    }
}

function handleResult(r) {
    switch (r.result) {
        case 'recorded':
            finish({ title: `${r.student?.name ?? ''} さん`, sub: `${r.status_label ?? '出席'}を記録しました`, tone: 'ok' }, r.message);
            return;
        case 'already':
            finish({ title: `${r.student?.name ?? ''} さん`, sub: `記録済みです（${r.status_label ?? ''}）`, tone: 'ok' }, r.message);
            return;
        case 'restart':
            showNotice(null);
            openIdentify(r.message);
            return;
        case 'closed':
        case 'not_enrolled':
        case 'revised':
            // やり直しても通らない
            showNotice({ title: '記録できませんでした', sub: r.message, tone: 'ng' });
            setStatus(r.message);
            identifyBtn.hidden = true;
            stopCamera();
            return;
        default:
            // mismatch・spoof・replay・challenge_failed：もう一度撮る（何回もだめなら、学籍番号から）
            retry(r.message ?? '確認できませんでした。もう一度お願いします。', 'ng');
    }
}

// やり直せるようにする（FACE_TRIES 回を超えたら、学籍番号から入れ直す）
function retry(message, tone = '') {
    tries++;
    if (tries >= FACE_TRIES) {
        showNotice(null);
        openIdentify(`${message}（${FACE_TRIES}回確かめられなかったので、学籍番号から入れ直してください）`);
        return;
    }
    showNotice({ title: 'もう一度お願いします', sub: message, tone });
    setStatus(message);
    startBtn.disabled = false;
}

startBtn.addEventListener('click', async () => {
    try {
        await prepareCamera();
        await checkFace();
    } catch (e) {
        console.error(e);
        setStatus(e.message);
        startBtn.disabled = false;
    }
});

identifyBtn.addEventListener('click', () => {
    if (!busy) openIdentify();
});

// =====================================================================
// はじめに
// =====================================================================

openIdentify();
// AI モデルは、入力しているあいだに読み込んでおく（カメラは、学籍番号とキーワードが合ってから起動する）
prepareModels().catch((e) => console.warn('AIモデルを先に読み込めませんでした', e));