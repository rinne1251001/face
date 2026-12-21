// 共通の色・描画ヘルパー（キャラはすべて図形で描いたオリジナル）
export const C = {
    purple: '#534AB7',
    lilac: '#AFA9EC',
    navy: '#26215C',
    teal: '#1D9E75',
    coral: '#D85A30',
    gray: '#878787',
    light: '#D1D1D1',
    text: '#2C2C2C',
    sub: '#5E5E5E',
    white: '#FFFFFF',
};

const FONT_FAMILY = '"Hiragino Sans", "Noto Sans JP", "Yu Gothic", "Meiryo", sans-serif';
export const font = (size, weight = 400) => `${weight} ${size}px ${FONT_FAMILY}`;

export const clamp = (v, min, max) => Math.max(min, Math.min(max, v));

// 角丸四角形（古いブラウザでも動くように自前実装）
export function rr(c, x, y, w, h, r) {
    c.beginPath();
    c.moveTo(x + r, y);
    c.arcTo(x + w, y, x + w, y + h, r);
    c.arcTo(x + w, y + h, x, y + h, r);
    c.arcTo(x, y + h, x, y, r);
    c.arcTo(x, y, x + w, y, r);
    c.closePath();
}

// 地面（offset を増やすと流れて見える）
export function drawGround(c, y, offset = 0, width = 640) {
    c.strokeStyle = C.gray;
    c.lineWidth = 1;
    c.beginPath();
    c.moveTo(0, y + 0.5);
    c.lineTo(width, y + 0.5);
    c.stroke();
    c.fillStyle = C.light;
    for (let i = 0; i < 14; i++) {
        const gx = (((i * 53 - offset) % 700) + 700) % 700 - 30;
        c.fillRect(gx, y + 8 + (i % 3) * 6, 8, 2);
    }
}

// ライフ表示（●○）
export function drawLives(c, x, y, life, max = 3) {
    for (let i = 0; i < max; i++) {
        c.beginPath();
        c.arc(x - i * 16, y, 5, 0, Math.PI * 2);
        if (i < max - life) {
            c.strokeStyle = C.gray;
            c.lineWidth = 1.5;
            c.stroke();
        } else {
            c.fillStyle = C.coral;
            c.fill();
        }
    }
}

/**
 * カメラロボ
 * (x, y) は体の中心。足の裏は y + 34。
 * state: 'idle' | 'run' | 'jump' | 'up' | 'dead'
 */
export function drawRobot(c, x, y, f, { state = 'idle', lookX = null, scale = 1 } = {}) {
    c.save();
    c.translate(x, y);
    c.scale(scale, scale);

    const running = state === 'run';
    const still = state === 'jump' || state === 'dead';
    const bob = running ? Math.abs(Math.sin(f * 0.3)) * 3 : still ? 0 : Math.sin(f * 0.06) * 4;
    const leg = running ? Math.sin(f * 0.4) * 4 : 0;
    c.translate(0, -bob);

    // 足
    c.fillStyle = C.gray;
    c.fillRect(-14, 22, 6, 12 + leg);
    c.fillRect(8, 22, 6, 12 - leg);

    // 体・シャッターボタン・ランプ
    c.fillStyle = C.purple;
    rr(c, -26, -24, 52, 46, 10);
    c.fill();
    c.fillStyle = C.lilac;
    c.fillRect(-12, -32, 16, 9);
    c.fillStyle = C.coral;
    c.beginPath();
    c.arc(18, -17, 3, 0, Math.PI * 2);
    c.fill();

    // レンズ（目）
    c.fillStyle = C.white;
    c.beginPath();
    c.arc(2, 0, 15, 0, Math.PI * 2);
    c.fill();

    if (state === 'dead') {
        c.strokeStyle = C.navy;
        c.lineWidth = 3;
        c.lineCap = 'round';
        c.beginPath();
        c.moveTo(-5, -7);
        c.lineTo(9, 7);
        c.moveTo(9, -7);
        c.lineTo(-5, 7);
        c.stroke();
    } else {
        const lx = lookX ?? (state === 'idle' ? Math.sin(f * 0.03) * 6 : 3);
        const ly = state === 'up' ? -5 : 0;
        c.fillStyle = C.navy;
        c.beginPath();
        c.arc(2 + lx, ly, 8, 0, Math.PI * 2);
        c.fill();
        c.fillStyle = C.white;
        c.beginPath();
        c.arc(5 + lx, ly - 3, 2.5, 0, Math.PI * 2);
        c.fill();
    }

    c.restore();
}
