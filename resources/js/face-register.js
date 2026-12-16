import {
    init, startCamera, warmupDetection, attachOverlay, startPreview,
    analyze, cropFace, postJson, sleep, MODEL_VERSION,
} from './face-engine.js';

window.faceAppStarted = true;

const root = document.getElementById('face-register');
const statusEl = document.getElementById('status');
const video = document.getElementById('video');
const overlayCanvas = document.getElementById('overlay');
const captureBtn = document.getElementById('captureBtn');
const saveBtn = document.getElementById('saveBtn');
const resetBtn = document.getElementById('resetBtn');
const thumbs = document.getElementById('thumbs');

const TARGET = 5;      // 撮影枚数
const MIN_SAVE = TARGET;    // 登録に必要な最低枚数
const INTERVAL = 1000; // 撮影間隔（ミリ秒）
// 登録時は、顔写真に入る範囲にほかの人が写っていないことを条件にし、③④⑤ の基準も厳しくする（face-quality.js の STRICT）
//   後ろに人が写っていても、切り取る範囲の外なら登録できる（face-engine.js の analyze() の singleInCrop）
const ANALYZE_OPTIONS = { singleInCrop: true, strict: true };
// 1枚目と同じ人とみなす類似度（コサイン類似度）。後ろの人と入れ替わって、別の人の写真が混ざらないようにする
//   本人と認めるしきい値（config/face.php の threshold。FACE_MATCH_THRESHOLD）と同じにする
const SAME_PERSON = 0.75;

// 2つの特徴量のコサイン類似度（1 に近いほど同じ顔）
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

const setStatus = (text) => { statusEl.textContent = text; };
let samples = [];

async function capture() {
    captureBtn.disabled = true;
    saveBtn.disabled = true;
    const deadline = Date.now() + 30000;

    while (samples.length < TARGET && Date.now() < deadline) {
        const r = await analyze(video, ANALYZE_OPTIONS);
        if (!r.ok) {
            setStatus(r.reason);
            await sleep(200);
            continue;
        }
        // 1枚目と別の人の顔なら使わない（後ろの人が前に出てきた、など）
        if (samples.length > 0 && cosine(samples[0].embedding, r.embedding) < SAME_PERSON) {
            setStatus('別の人の顔が写りました。登録する本人だけが、カメラの正面に立ってください。');
            await sleep(200);
            continue;
        }
        // 調べたのと同じ1コマから切り取る（調べたあとに、ほかの人が入ってきても写らないように）
        const image = cropFace(r.frame, r.face.box);
        samples.push({ embedding: r.embedding, image });
        thumbs.insertAdjacentHTML('beforeend', `<img src="${image}" alt="">`);
        setStatus(`${samples.length} / ${TARGET} 枚撮影しました。少しずつ顔の角度や表情を変えてください。`);
        await sleep(INTERVAL);
    }

    setStatus(samples.length >= MIN_SAVE
        ? `${samples.length}枚撮影しました。問題なければ「登録する」を押してください。`
        : '十分な枚数を撮影できませんでした。明るさや距離を調整して撮り直してください。');
    saveBtn.disabled = samples.length < MIN_SAVE;
    captureBtn.disabled = false;
}

async function save() {
    saveBtn.disabled = true;
    setStatus('送信しています…');
    try {
        const res = await postJson(root.dataset.storeUrl, { model_version: MODEL_VERSION, samples });
        setStatus(`${res.saved}枚を登録しました（合計 ${res.total} 枚）。生徒の詳細へ移ります…`);
        samples = [];
        thumbs.innerHTML = '';
        // 登録できたら、生徒の詳細へ移る（完了のメッセージは移った先で出る）
        if (res.redirect) {
            location.assign(res.redirect);
        }
    } catch (e) {
        setStatus('登録に失敗しました：' + e.message);
        saveBtn.disabled = false;
    }
}

function reset() {
    samples = [];
    thumbs.innerHTML = '';
    saveBtn.disabled = true;
    setStatus('撮り直します。枠が緑色になったら「撮影開始」を押してください。');
}

async function main() {
    try {
        await init(setStatus);
        await startCamera(video, setStatus);
        attachOverlay(video, overlayCanvas);
        await warmupDetection(video, setStatus);
    } catch (e) {
        setStatus('初期化に失敗しました：' + e.message);
        console.error(e);
        return;
    }
    startPreview(video, ANALYZE_OPTIONS);
    setStatus('枠が緑色になったら「撮影開始」を押してください。');
    captureBtn.disabled = false;
}

captureBtn.addEventListener('click', capture);
saveBtn.addEventListener('click', save);
resetBtn.addEventListener('click', reset);
main();