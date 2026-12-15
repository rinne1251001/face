// 顔の品質チェック（③ 顔全体が映っているか ④ 正面を向いているか ⑤ 目・鼻・口が隠れていないか）
// face-engine.js の analyze() から呼ばれる。画面や Human には触らず、計算だけをする
//
// ※ Human には「顔のこの部分が隠れている」と教えてくれる機能がない。
//   メッシュの点は、マスクで隠れていても口や鼻がありそうな位置に推測で打たれる。
//   そこで、点の位置の画像の色を調べて「肌が見えているか」を自分たちで判定する。

// しきい値。最初の値は目安なので、URL の最後に ?face-debug を付けて開き、
// 画面に出る数値を見ながら、教室の照明とメンバーの顔（マスクあり・なし、眼鏡、前髪など）で調整する
export const QUALITY = {
    edgeMargin: 0.02,       // ③ 目・鼻・口・あごが、映像の端からこの割合（2%）より内側にあること
    maxYaw: 20,             // ④ 左右の向きの上限（度）
    maxPitch: 20,           // ④ 上下の向きの上限（度）
    maxRoll: 30,            // ④ 首のかしげの上限（度。これより小さい傾きは detector.rotation で直る）
    maxSkinDiff: 20,        // ⑤ 頬・あごの色と、眉間の肌の色の差の上限（色味 Cb・Cr の距離）※判定：小さい→厳しい、大きい→緩い
    minLipRedness: 2.5,       // ⑤ 唇の赤み（唇の Cr − 頬の Cr）の下限 ※判定：小さい→緩い、大きい→厳しい
    minEyeContrast: 18,     // ⑤ 目の周りの明暗のばらつき（明るさの標準偏差）の下限 ※判定：小さい→緩い、大きい→厳しい
    minEyeBrightness: 0.45, // ⑤ 目の周りの明るさ ÷ 眉間の明るさ の下限 ※判定：小さい→緩い、大きい→厳しい
    stableFrames: 3,        // カメラ映像で、続けて合格しないといけないフレーム数
    // ⑥ なりすまし対策（face-engine.js の checkFace() が使う）。サーバーの config/face.php の min_real・min_live と同じ値にする
    minReal: 0.45,           // ⑥ 本物の顔らしさ（Human の antispoof。0〜1）の下限 ※判定：小さい→緩い、大きい→厳しい
    minLive: 0.6,           // ⑥ 生きた顔らしさ（Human の liveness。0〜1）の下限 ※判定：小さい→緩い、大きい→厳しい
};

// 顔写真を登録するときに上書きする値（登録は照合より厳しくする）
export const STRICT = {
    maxYaw: 15,
    maxPitch: 15,
    stableFrames: 5,
};

// メッシュの点の番号（MediaPipe FaceMesh の 468 点。Human の src/face/facemeshcoords.ts と同じ番号）
// right / left は「本人から見て」の右・左（カメラの映像では反対側に写る）
const P = {
    rightEyeOuter: 33, rightEyeInner: 133, rightEyeTop: 159, rightEyeBottom: 145,
    leftEyeOuter: 263, leftEyeInner: 362, leftEyeTop: 386, leftEyeBottom: 374,
    glabella: 9,        // 眉間
    noseTip: 1,         // 鼻先
    upperLipTop: 0, upperLipBottom: 13, lowerLipTop: 14, lowerLipBottom: 17,
    mouthRight: 61, mouthLeft: 291,
    rightCheek: 205, leftCheek: 425,
    chin: 199,          // 下唇とあご先の間
    chinBottom: 152,    // あご先
};
const MESH_POINTS = 468;

// ③ で映像の内側にあることを確かめる点
const FRAME_POINTS = [P.rightEyeOuter, P.leftEyeOuter, P.noseTip, P.mouthRight, P.mouthLeft, P.chinBottom];

export function qualityRules(strict = false) {
    return strict ? { ...QUALITY, ...STRICT } : QUALITY;
}

const toDeg = (rad) => (rad * 180) / Math.PI;
const fail = (reason, short, quality) => ({ ok: false, reason, short, quality });

// ③④⑤ をまとめて調べる
//   face   … Human の結果の顔（meshRaw と rotation を使う）
//   frame  … 検出に使った1コマの大きさと画素 { width, height, readPixels(x, y, w, h) }
//   rules  … qualityRules() の値
// 戻り値 … { ok, reason, short, quality }（quality は数値の記録。?face-debug のときに画面に出す）
export function checkQuality(face, frame, rules = QUALITY) {
    const mesh = face.meshRaw;
    if (!mesh || mesh.length < MESH_POINTS) {
        return fail('顔の形を読み取れませんでした。カメラの正面に立ってください。', '読み取り中', null);
    }

    const quality = {};

    // ③ 顔全体が映っているか：目・鼻・口・あごの点が、映像の内側にあるか
    //    （映像の外にはみ出した部分にも、メッシュは推測で点を打つ。その点は 0〜1 の外になる）
    const m = rules.edgeMargin;
    const inside = FRAME_POINTS.every((i) => {
        const [x, y] = mesh[i];
        return x >= m && x <= 1 - m && y >= m && y <= 1 - m;
    });
    if (!inside) return fail('顔全体がカメラに入るようにしてください。', '顔全体を入れてください', quality);

    // ④ 正面を向いているか：メッシュから計算された顔の角度（ラジアン）を度にして比べる
    const angle = face.rotation?.angle;
    if (!angle) return fail('顔の向きを読み取れませんでした。カメラの正面を向いてください。', '正面を向いてください', quality);
    quality.yaw = toDeg(angle.yaw);
    quality.pitch = toDeg(angle.pitch);
    quality.roll = toDeg(angle.roll);
    if (Math.abs(quality.yaw) > rules.maxYaw) {
        return fail('顔を左右に向けず、カメラの正面を向いてください。', '正面を向いてください', quality);
    }
    if (Math.abs(quality.pitch) > rules.maxPitch) {
        return fail('顔を上げすぎ・下げすぎないで、カメラの正面を向いてください。', '正面を向いてください', quality);
    }
    if (Math.abs(quality.roll) > rules.maxRoll) {
        return fail('首を傾けず、まっすぐにしてください。', 'まっすぐにしてください', quality);
    }

    // ⑤ 目・鼻・口が隠れていないか
    const occ = measureOcclusion(mesh, frame);
    if (!occ) return fail('顔を読み取れませんでした。カメラの正面に立ってください。', '読み取り中', quality);
    Object.assign(quality, occ);

    // 口元：頬・あごが眉間の肌と違う色（マスクの色）か、唇の赤みがない（マスクで隠れている）なら不合格
    if (quality.skinDiff > rules.maxSkinDiff || quality.lipRedness < rules.minLipRedness) {
        return fail('マスクなどで口元が隠れています。外してからカメラに向いてください。', 'マスクを外してください', quality);
    }
    // 目：暗くて、しかも明暗の差がない（サングラスや手で隠れている）なら不合格
    //    （明るさと明暗の差の両方で見る。目を細めているだけの人を落とさないため）
    const covered = (eye) => eye.contrast < rules.minEyeContrast && eye.brightness < rules.minEyeBrightness;
    if (covered(quality.eyeR) || covered(quality.eyeL)) {
        return fail('サングラスや手などで目が隠れています。', '目が隠れています', quality);
    }

    return { ok: true, reason: '', short: '', quality };
}

// ⑤ の数値を測る。測れないときは null
function measureOcclusion(mesh, frame) {
    const W = frame.width;
    const H = frame.height;
    const pt = (i) => [mesh[i][0] * W, mesh[i][1] * H]; // 0〜1 → 画素の位置
    const mid = (a, b) => {
        const [ax, ay] = pt(a);
        const [bx, by] = pt(b);
        return [(ax + bx) / 2, (ay + by) / 2];
    };
    const dist = (a, b) => {
        const [ax, ay] = pt(a);
        const [bx, by] = pt(b);
        return Math.hypot(ax - bx, ay - by);
    };

    // 大きさの基準：両目の外側の端の間の距離（顔が大きく写るほど、調べる範囲も広くする）
    const unit = dist(P.rightEyeOuter, P.leftEyeOuter);
    if (!(unit > 0)) return null;

    // 色を調べる場所（at：中心、half：正方形の半分の辺の長さ）
    const spots = {
        ref: { at: pt(P.glabella), half: 0.06 * unit },        // 基準の肌：眉間（マスクにも前髪にも隠れにくい）
        cheekR: { at: pt(P.rightCheek), half: 0.07 * unit },
        cheekL: { at: pt(P.leftCheek), half: 0.07 * unit },
        chin: { at: pt(P.chin), half: 0.06 * unit },
        lipU: { at: mid(P.upperLipTop, P.upperLipBottom), half: 0.03 * unit }, // 上唇のまんなか
        lipL: { at: mid(P.lowerLipTop, P.lowerLipBottom), half: 0.03 * unit }, // 下唇のまんなか
        eyeR: { at: mid(P.rightEyeTop, P.rightEyeBottom), half: 0.35 * dist(P.rightEyeOuter, P.rightEyeInner) },
        eyeL: { at: mid(P.leftEyeTop, P.leftEyeBottom), half: 0.35 * dist(P.leftEyeOuter, P.leftEyeInner) },
    };
    for (const s of Object.values(spots)) s.half = Math.max(2, s.half);

    // 調べる場所をすべて含む範囲の画素を、まとめて1回で読む
    const xs = Object.values(spots).flatMap((s) => [s.at[0] - s.half, s.at[0] + s.half]);
    const ys = Object.values(spots).flatMap((s) => [s.at[1] - s.half, s.at[1] + s.half]);
    const left = Math.max(0, Math.floor(Math.min(...xs)));
    const top = Math.max(0, Math.floor(Math.min(...ys)));
    const right = Math.min(W, Math.ceil(Math.max(...xs)) + 1);
    const bottom = Math.min(H, Math.ceil(Math.max(...ys)) + 1);
    if (right - left < 1 || bottom - top < 1) return null;
    const pixels = { data: frame.readPixels(left, top, right - left, bottom - top), left, top, width: right - left, height: bottom - top };

    const s = {};
    for (const [key, spot] of Object.entries(spots)) {
        s[key] = patchStats(pixels, spot.at[0], spot.at[1], spot.half);
        if (!s[key]) return null;
    }

    const chroma = (a, b) => Math.hypot(a.cb - b.cb, a.cr - b.cr); // 色味の差（明るさは比べない。照明の影響を受けにくくするため）
    const eye = (e) => ({ contrast: e.ySd, brightness: e.y / Math.max(1, s.ref.y) });

    return {
        // 頬・あご と 眉間の色の差（3か所のまんなかの値。片側だけ影になっていても大きくならないように）
        skinDiff: median([chroma(s.cheekR, s.ref), chroma(s.cheekL, s.ref), chroma(s.chin, s.ref)]),
        // 唇の赤み（唇の Cr − 頬の Cr）。マスクなら唇も頬も同じ布なので 0 に近くなる
        lipRedness: (s.lipU.cr + s.lipL.cr) / 2 - (s.cheekR.cr + s.cheekL.cr) / 2,
        eyeR: eye(s.eyeR),
        eyeL: eye(s.eyeL),
        // 調べた場所（0〜1。?face-debug のときに画面に四角を描くのに使う）
        spots: Object.fromEntries(Object.entries(spots).map(([key, spot]) => [key, {
            x: spot.at[0] / W, y: spot.at[1] / H, hx: spot.half / W, hy: spot.half / H,
        }])),
    };
}

// 正方形の範囲の、明るさ（Y）と色味（Cb・Cr）の平均と、明るさの標準偏差
// 色の変換は BT.601（JPEG と同じ式）。値はどれも 0〜255
export function patchStats(pixels, cx, cy, half) {
    const x0 = Math.max(0, Math.round(cx - half) - pixels.left);
    const y0 = Math.max(0, Math.round(cy - half) - pixels.top);
    const x1 = Math.min(pixels.width, Math.round(cx + half) - pixels.left + 1);
    const y1 = Math.min(pixels.height, Math.round(cy + half) - pixels.top + 1);
    let n = 0;
    let sy = 0;
    let syy = 0;
    let scb = 0;
    let scr = 0;
    for (let y = y0; y < y1; y++) {
        for (let x = x0; x < x1; x++) {
            const k = (y * pixels.width + x) * 4;
            const r = pixels.data[k];
            const g = pixels.data[k + 1];
            const b = pixels.data[k + 2];
            const lum = 0.299 * r + 0.587 * g + 0.114 * b;
            sy += lum;
            syy += lum * lum;
            scb += 128 - 0.168736 * r - 0.331264 * g + 0.5 * b;
            scr += 128 + 0.5 * r - 0.418688 * g - 0.081312 * b;
            n++;
        }
    }
    if (n === 0) return null;
    const y = sy / n;
    return { y, ySd: Math.sqrt(Math.max(0, syy / n - y * y)), cb: scb / n, cr: scr / n };
}

function median(values) {
    const v = [...values].sort((a, b) => a - b);
    return v[Math.floor(v.length / 2)];
}

// ?face-debug のときに画面に出す1行の文字
export function describeQuality(q) {
    if (!q) return '';
    const f = (v, d = 0) => (v === undefined ? '-' : v.toFixed(d));
    const eye = (e) => (e ? `${f(e.contrast)}/${f(e.brightness, 2)}` : '-');
    return `向き 左右${f(q.yaw)}° 上下${f(q.pitch)}° 傾き${f(q.roll)}°`
        + ` | 肌の差${f(q.skinDiff, 1)} 唇${f(q.lipRedness, 1)}`
        + ` | 目 右${eye(q.eyeR)} 左${eye(q.eyeL)}`
        + ` | 本物${f(q.real, 2)} 生体${f(q.live, 2)}`;
}