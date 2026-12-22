// 顔認識エンジン（Human）の共通処理
import { Human } from '@vladmandic/human';
import { checkQuality, qualityRules, describeQuality } from './face-quality.js';
import { cameraErrorMessage } from './camera-errors.js';

// config/face.php の model_version と一致させる
export const MODEL_VERSION = 'human-3.3.6-faceres';

// URL の最後に ?face-debug を付けて開くと、③④⑤ の数値と調べた場所を画面に出す（しきい値の調整用）
const DEBUG = new URLSearchParams(location.search).has('face-debug');

const MIN_FACE_PX = 120; // 顔の幅の最小ピクセル数
const MIN_SCORE = 0.6;   // 検出の信頼度の下限
const MAX_FACES = 3;     // 同時に検出する顔の数（一番大きい顔を照合対象にする）
// 後ろに人が写っていても、照合・登録するのは手前の1人（いちばん大きい顔）だけ
//   ほかの顔の面積が、いちばん大きい顔のこの割合以上なら、どちらが本人か決められないので「1人だけ写してください」にする
//   （0.6 … 顔の幅でおよそ 0.77 倍。並んで立っている2人は断り、1歩以上うしろの人は気にしない）
const AMBIGUOUS_AREA = 0.6;
// 登録のとき：顔写真として切り取る正方形（cropBox()）に、ほかの顔がこの割合以上入っていたら登録しない
//   （ほかの顔の枠の面積のうち、正方形に入っている割合。枠の角が少しかかるくらいは気にしない）
const CROP_OVERLAP = 0.1;
const REQUIRED_MODELS = ['blazeface', 'facemesh', 'faceres', 'antispoof', 'liveness'];
const GPU_BACKENDS = ['webgl', 'humangl', 'webgpu'];
const COLORS = { ok: '#16a34a', warn: '#f59e0b', ng: '#dc2626', other: '#9ca3af' };

// WebGL が使えないパソコンで使う、WebAssembly の本体の置き場所（自分のサイト。CSP で、外の CDN からの読み込みは許していない）
//   public/models/tfjs-wasm/ の3つのファイルは、npm の @tensorflow/tfjs-backend-wasm 4.22.0 の dist/ にあるもの
//   Human に組み込まれている TensorFlow.js と同じ版でないと動かないので、Human の版を上げるときは、一緒に入れ替える
//   （組み込まれている版は、node_modules/@vladmandic/human/package.json の @tensorflow/tfjs-backend-wasm）
const WASM_PATH = '/models/tfjs-wasm/';

const human = new Human({
    modelBasePath: '/models/human/',
    wasmPath: WASM_PATH, // 決めないと、Human は cdn.jsdelivr.net へ読みに行く
    backend: 'webgl',
    cacheSensitivity: 0, // 前フレームの結果を使い回さない
    face: {
        enabled: true,
        detector: { rotation: true, maxDetected: MAX_FACES },
        mesh: { enabled: true },
        iris: { enabled: false },
        description: { enabled: true },
        emotion: { enabled: false },
        // ⑥ なりすまし対策（写真・スマホの画面・録画をカメラに向けたものを見分ける。しきい値は readLiveness()）
        antispoof: { enabled: true }, // face.real … 本物の顔らしさ（0〜1）
        liveness: { enabled: true },  // face.live … 生きた顔らしさ（0〜1）
    },
    body: { enabled: false },
    hand: { enabled: false },
    object: { enabled: false },
    segmentation: { enabled: false },
    gesture: { enabled: false }, // 顔の向きは face-quality.js の④（face.rotation の角度）で調べるので使わない
});

let detectQueue = Promise.resolve(); // 検出を1つずつ順番に実行するための待ち行列
let overlay = null;                  // { video, canvas }
let pinned = null;                   // 照合結果の表示 { text, color, until }
let passStreak = 0;                  // カメラ映像で、続けて合格したフレーム数
let liveness = null;                 // ⑥ なりすまし対策のしきい値 { minReal, minLive }（init() で画面から読む）

const backendName = () => {
    try { return human.tf.getBackend() ?? ''; } catch { return ''; }
};

// 一定時間で終わらなければエラーにする
function withTimeout(promise, ms, label) {
    let timer;
    const timeout = new Promise((_, reject) => {
        timer = setTimeout(() => reject(new Error(`${label}が${ms / 1000}秒以内に終わりませんでした。`)), ms);
    });
    return Promise.race([promise, timeout]).finally(() => clearTimeout(timer));
}

// human.detect を同時に走らせず、順番に実行する
// 検出の直前に映像の1コマを canvas に写し、それを検出する。
// 戻り値の frame は検出したのと同じ1コマなので、⑤ で色を調べるときに顔の点とずれない
function detect(input) {
    const run = detectQueue.then(async () => {
        const frame = snapshot(input);
        const result = await human.detect(frame);
        return { result, frame };
    });
    detectQueue = run.catch(() => { });
    return run;
}

// 映像や画像の今の1コマを、元の大きさのまま canvas に写す
function snapshot(input) {
    const width = input.videoWidth || input.naturalWidth || input.width;
    const height = input.videoHeight || input.naturalHeight || input.height;
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    // 画素を何度も読むので willReadFrequently を付ける（読み出しが速くなる）
    canvas.getContext('2d', { willReadFrequently: true }).drawImage(input, 0, 0, width, height);
    return canvas;
}

// ⑥ なりすまし対策のしきい値（サーバーの config/face.php の min_real・min_live）を、画面から読む（partials/face-config.blade.php）
//   minReal … 本物の顔らしさ（Human の antispoof。0〜1）の下限 ／ minLive … 生きた顔らしさ（Human の liveness。0〜1）の下限
//   ※判定：小さい→緩い、大きい→厳しい
//   読めなければエラーにする（値がないまま比べると、どんな顔も合格になってしまうため）
function readLiveness() {
    const data = document.getElementById('face-config')?.dataset;
    const values = { minReal: Number.parseFloat(data?.minReal), minLive: Number.parseFloat(data?.minLive) };
    if (!Object.values(values).every(Number.isFinite)) {
        throw new Error('顔認証の設定を読み込めませんでした。ページを再読み込みしてください。');
    }
    return values;
}

// 初期化：進み具合を onStatus で画面に知らせる
export async function init(onStatus = () => { }) {
    liveness = readLiveness();
    onStatus('計算エンジン（WebGL）を準備しています…');
    // WebGL が使えないと、TensorFlow.js は（Human の wasmPath を見ずに）自動で WASM を試すので、その前に置き場所を教えておく
    //   教えておかないと、いま開いている画面の URL の下を探して 404 になり、そのあとの切り替えもできなくなる
    human.tf.setWasmPaths(WASM_PATH);
    try {
        await withTimeout(human.init(), 30000, '計算エンジンの準備');
    } catch (e) {
        console.warn(e);
    }

    if (!GPU_BACKENDS.includes(backendName())) {
        onStatus('WebGLが使えないため、WASMに切り替えています…');
        // もう自動で切り替わっていれば、そのまま使う（WASM を2回準備しようとすると、TensorFlow.js がエラーにする）
        if (backendName() !== 'wasm') {
            human.config.backend = 'wasm';
            await withTimeout(human.init(), 30000, 'WASMへの切り替え');
        }
    }

    const timer = setInterval(() => {
        const pct = Math.round(human.models.stats().percentageLoaded * 100);
        onStatus(`AIモデルを読み込んでいます… ${pct}%（${backendName()}）`);
    }, 500);
    try {
        await withTimeout(human.load(), 180000, 'AIモデルの読み込み');
    } finally {
        clearInterval(timer);
    }

    const loaded = human.models.stats().modelStats.filter((m) => m.loaded).map((m) => m.name);
    const missing = REQUIRED_MODELS.filter((m) => !loaded.includes(m));
    if (missing.length > 0) {
        throw new Error(`モデルを読み込めませんでした：${missing.join(', ')}`);
    }
    onStatus(`AIモデルの準備ができました（${backendName()}）。`);
}

// カメラを起動して、映像を video に映す
//   起動できなかったときは、理由が分かる文の Error を投げる（ほかのアプリが使っている・許可されていない・カメラがない など。camera-errors.js）
//   呼ぶ側は、これまでどおり e.message を画面に出す
export async function startCamera(video, onStatus = () => { }) {
    if (!navigator.mediaDevices?.getUserMedia) {
        throw new Error('このアドレスではカメラを使えません。http://127.0.0.1:8000 か https:// で開いてください。');
    }
    onStatus('カメラを起動しています…（許可を求められたら「許可」を押してください）');
    let stream;
    try {
        stream = await navigator.mediaDevices.getUserMedia({
            video: { width: 640, height: 480, facingMode: 'user' },
            audio: false,
        });
    } catch (e) {
        console.error(e); // ブラウザが知らせてきた元の理由（name と message）は、開発者ツールで見られるように残す
        throw new Error(cameraErrorMessage(e), { cause: e });
    }
    video.srcObject = stream;
    await video.play();
}

// 最初の1回の検出はGPUの準備で時間がかかるため、経過時間を表示しながら先に済ませる
export async function warmupDetection(input, onStatus = () => { }) {
    const t0 = performance.now();
    const elapsed = () => Math.round((performance.now() - t0) / 1000);
    onStatus('初回の検出を準備しています…');
    const timer = setInterval(() => {
        onStatus(`初回の検出を準備しています…（${elapsed()}秒経過／初回は数十秒かかることがあります）`);
    }, 1000);
    try {
        await withTimeout(detect(input), 90000, '初回の検出');
    } finally {
        clearInterval(timer);
    }
    return Math.round(performance.now() - t0);
}

// 枠線を描くキャンバスをカメラ映像に重ねる（startCamera の後に呼ぶ）
export function attachOverlay(video, canvas) {
    // 映像の縦横比を CSS の --camera-ratio に入れる（.camera の幅を「高さが 90dvh になる幅」までにするのに使う）
    // カメラやスマホの向きで 4:3 以外になることがあるので、実際の映像の大きさを使う
    video.closest('.camera')?.style.setProperty('--camera-ratio', `${video.videoWidth} / ${video.videoHeight}`);
    overlay = { video, canvas };

    // canvas の画素数を「画面に表示されている大きさ × 画面の倍率」に合わせる。
    // 映像の画素数（640×480）のままにすると、大きく引き伸ばして表示されるので、枠の線や文字がぼやける
    const fit = () => {
        const scale = window.devicePixelRatio || 1;
        const width = Math.round(canvas.clientWidth * scale) || video.videoWidth;
        const height = Math.round(canvas.clientHeight * scale) || video.videoHeight;
        // 大きさを入れ直すと canvas の絵は消える（次に検出したときにまた描かれる）ので、変わったときだけにする
        if (canvas.width !== width || canvas.height !== height) {
            canvas.width = width;
            canvas.height = height;
        }
    };
    fit();
    new ResizeObserver(fit).observe(canvas); // ウィンドウの大きさを変えたときなどに合わせ直す
}

// 照合結果などを、対象の顔の枠に一定時間表示する
export function showLabel(text, ok, ms = 3000) {
    pinned = { text, color: ok ? COLORS.ok : COLORS.ng, until: Date.now() + ms };
}

// 映像を検出し続けて枠線を更新する（戻り値の関数を呼ぶと止まる）
export function startPreview(video, options = {}) {
    let stopped = false;
    (async () => {
        while (!stopped) {
            if (!document.hidden && !video.paused) {
                try {
                    await analyze(video, options);
                } catch (e) {
                    console.warn(e);
                }
            }
            await sleep(100);
        }
    })();
    return () => { stopped = true; };
}

// 顔を検出し、一番大きい顔の品質をチェックする。カメラ映像なら枠線も描く
//   後ろに人が写っていても、いちばん大きい顔だけを調べる（同じくらいの大きさの顔があれば「1人だけ写してください」）
//   singleInCrop … 顔写真として切り取る範囲に、ほかの人が入っていないことを条件にする（登録のとき）
//   strict       … ③④⑤ の基準を厳しくする（登録のとき。face-quality.js の STRICT）
export async function analyze(input, { singleInCrop = false, strict = false } = {}) {
    const { result, frame } = await detect(input);
    const faces = result.face ?? [];
    const area = (f) => f.box[2] * f.box[3];
    let target = -1;
    faces.forEach((f, i) => {
        if (target < 0 || area(f) > area(faces[target])) target = i;
    });

    const rules = qualityRules(strict);
    // ⑥ なりすまし対策は、カメラ映像のときだけ調べる（管理画面の照合テストで、画像ファイルを調べるときは調べない）
    let check = checkFace(result, target, singleInCrop, frame, rules, input instanceof HTMLVideoElement);
    // カメラ映像は、続けて合格したときだけ ok にする（1コマだけの偶然の合格を防ぐ）
    if (input instanceof HTMLVideoElement) check = holdUntilStable(check, rules.stableFrames);
    if (DEBUG && !(overlay && input === overlay.video)) console.log('face-debug', check.reason || '合格', describeQuality(check.quality));
    if (overlay && input === overlay.video) drawOverlay(faces, target, check);
    return check;
}

function checkFace(result, t, singleInCrop, frame, rules, checkSpoof) {
    const face = result.face?.[t] ?? null;
    const fail = (reason, short, quality = null) => ({ ok: false, reason, short, face, quality });

    if (result.error) return fail('検出エラー：' + result.error, 'エラー');
    if (!face) return fail('顔が見つかりません。', '');

    // ほかに写っている顔（検出の信頼度が低いもの … 顔ではないかもしれないもの は数えない）
    const others = result.face.filter((f, i) => i !== t && (f.score ?? 0) >= MIN_SCORE);
    // いちばん大きい顔と同じくらいの大きさの顔がある → どちらを照合・登録すればいいか分からない
    if (others.some((f) => boxArea(f.box) >= boxArea(face.box) * AMBIGUOUS_AREA)) {
        return fail('カメラに写るのは1人だけにしてください。', '1人だけ写してください');
    }
    // 登録のとき：顔写真に入る範囲に、ほかの人の顔が入っている
    if (singleInCrop) {
        const crop = cropBox(face.box, frame.width, frame.height);
        if (others.some((f) => overlapRatio(f.box, crop) >= CROP_OVERLAP)) {
            return fail('カメラに写るのは1人だけにしてください（顔写真に入る範囲に、ほかの人が写っています）。', '1人だけ写してください');
        }
    }
    if (face.score < MIN_SCORE) return fail('顔がはっきり写っていません。明るい場所で試してください。', '不鮮明');
    if (face.box[2] < MIN_FACE_PX) return fail('もう少しカメラに近づいてください。', '近づいてください');

    // ③ 顔全体が映っているか ④ 正面を向いているか ⑤ 目・鼻・口が隠れていないか（face-quality.js）
    const ctx = frame.getContext('2d');
    const q = checkQuality(face, {
        width: frame.width,
        height: frame.height,
        readPixels: (x, y, w, h) => ctx.getImageData(x, y, w, h).data,
    }, rules);
    if (!q.ok) return fail(q.reason, q.short, q.quality);

    // ⑥ 本物の顔か（写真・スマホの画面・録画ではないか）。Human は値が 0 のときは入れないので、ないときは 0 とみなす
    const spoof = { real: face.real ?? 0, live: face.live ?? 0 };
    const quality = { ...q.quality, ...spoof }; // ?face-debug の表示に出す
    if (checkSpoof && (spoof.real < liveness.minReal || spoof.live < liveness.minLive)) {
        return fail('写真や画面ではなく、本人がカメラの前に立ってください。', '本人を確認できません', quality);
    }

    if (!face.embedding?.length) return fail('特徴量を取得できませんでした。', '読み取り失敗', quality);

    // frame … 調べた1コマ（登録では、この1コマから顔写真を切り取る。調べたあとに人が入ってきても写らないように）
    return { ok: true, reason: '', short: '認識中', face, embedding: Array.from(face.embedding), spoof, quality, frame };
}

// 続けて need 回合格するまでは「確認中」にしておく
// （登録の画面では、枠線の更新と撮影の2か所から呼ばれるが、どちらも同じ映像の別々のコマなので、続けて数えてよい）
function holdUntilStable(check, need) {
    if (!check.ok) {
        passStreak = 0;
        return check;
    }
    passStreak++;
    if (passStreak >= need) return check;
    return {
        ok: false,
        reason: '確認しています。そのまま動かないでください。',
        short: '確認中',
        face: check.face,
        quality: check.quality,
    };
}

function drawOverlay(faces, target, check) {
    const { canvas } = overlay;
    const ctx = canvas.getContext('2d');
    const W = canvas.width;
    const H = canvas.height;
    const lw = Math.max(2, Math.round(W / 200));  // 線の太さ
    const fs = Math.max(14, Math.round(W / 32));  // 文字の大きさ
    const pad = Math.round(fs * 0.3);

    ctx.clearRect(0, 0, W, H);
    ctx.lineWidth = lw;
    ctx.font = `bold ${fs}px sans-serif`;
    ctx.textBaseline = 'top';

    faces.forEach((face, i) => {
        const [rx, ry, rw, rh] = face.boxRaw; // 0〜1 に正規化された枠
        const x = rx * W;
        const y = ry * H;
        const w = rw * W;
        const h = rh * H;

        let color = COLORS.other;
        let label = '対象外';
        if (i === target) {
            if (pinned && Date.now() < pinned.until) {
                color = pinned.color;
                label = pinned.text;
            } else {
                color = check.ok ? COLORS.ok : COLORS.warn;
                label = check.short;
            }
        }

        ctx.strokeStyle = color;
        ctx.strokeRect(x, y, w, h);
        if (!label) return;

        const tw = ctx.measureText(label).width + pad * 2;
        const th = fs + pad * 2;
        const ly = y - th >= 0 ? y - th : y + h; // 枠の上に入らなければ下に出す
        ctx.fillStyle = color;
        ctx.fillRect(x - lw / 2, ly, tw, th);
        ctx.fillStyle = '#fff';
        ctx.fillText(label, x - lw / 2 + pad, ly + pad);
    });

    if (DEBUG) drawDebug(ctx, W, H, check);
}

// ?face-debug のとき：⑤ で色を調べた場所を水色の四角で描き、数値を画面の下に出す
function drawDebug(ctx, W, H, check) {
    const q = check.quality;
    if (!q) return;
    ctx.lineWidth = 1;
    ctx.strokeStyle = '#22d3ee';
    for (const s of Object.values(q.spots ?? {})) {
        ctx.strokeRect((s.x - s.hx) * W, (s.y - s.hy) * H, s.hx * 2 * W, s.hy * 2 * H);
    }

    const fs = Math.max(12, Math.round(W / 60));
    const lines = [check.ok ? '合格' : `不合格：${check.short || check.reason}`, describeQuality(q)];
    ctx.font = `${fs}px sans-serif`;
    ctx.textBaseline = 'top';
    const lh = Math.round(fs * 1.4);
    const top = H - lh * lines.length - 4;
    ctx.fillStyle = 'rgba(0, 0, 0, 0.6)';
    ctx.fillRect(0, top - 4, W, lh * lines.length + 8);
    ctx.fillStyle = '#fff';
    lines.forEach((line, i) => ctx.fillText(line, 6, top + i * lh));
}

// 枠 [x, y, 幅, 高さ] の面積
const boxArea = ([, , w, h]) => w * h;

// 枠 a のうち、枠 b に入っている部分の割合（0〜1）
function overlapRatio(a, b) {
    const w = Math.min(a[0] + a[2], b[0] + b[2]) - Math.max(a[0], b[0]);
    const h = Math.min(a[1] + a[3], b[1] + b[3]) - Math.max(a[1], b[1]);
    return w > 0 && h > 0 && boxArea(a) > 0 ? (w * h) / boxArea(a) : 0;
}

// 顔写真として切り取る正方形 [x, y, 一辺, 一辺]（映像の大きさ srcW × srcH の中の位置）
//   顔の 1.5 倍。ただし映像の中に収める（はみ出すと、その部分が黒く写るため）
//   cropFace() と、登録のときの「切り取る範囲にほかの人が入っていないか」（checkFace()）で同じ正方形を使う
export function cropBox(box, srcW, srcH) {
    const [x, y, w, h] = box;
    const side = Math.min(Math.max(w, h) * 1.5, srcW, srcH);
    const sx = Math.min(Math.max(x + w / 2 - side / 2, 0), srcW - side);
    const sy = Math.min(Math.max(y + h / 2 - side / 2, 0), srcH - side);
    return [sx, sy, side, side];
}

// 顔の周辺を正方形に切り出して JPEG の data URL にする（切り取る範囲は cropBox()）
export function cropFace(input, box, size = 224) {
    const srcW = input.videoWidth || input.naturalWidth || input.width;
    const srcH = input.videoHeight || input.naturalHeight || input.height;
    const [sx, sy, side] = cropBox(box, srcW, srcH);
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = size;
    canvas.getContext('2d').drawImage(input, sx, sy, side, side, 0, 0, size, size);
    return canvas.toDataURL('image/jpeg', 0.9);
}

// 複数フレームの特徴量を正規化して平均する
export function averageEmbedding(list) {
    const sum = new Array(list[0].length).fill(0);
    for (const e of list) {
        const norm = Math.sqrt(e.reduce((s, v) => s + v * v, 0)) || 1;
        e.forEach((v, i) => { sum[i] += v / norm; });
    }
    return sum.map((v) => v / list.length);
}

export async function postJson(url, body) {
    const res = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        },
        body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.message ?? `通信エラー（${res.status}）`);
    return data;
}

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
));