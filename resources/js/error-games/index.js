// エラーページのミニゲーム本体
// 待機画面 → スペース / タップで抽選 → 遊び方 → ゲーム → 結果（リトライでまた抽選）
import { C, font, drawRobot, drawGround } from './robot';
import runner from './runner';
import catchGame from './catch';
import breakout from './breakout';

const GAMES = { runner, catch: catchGame, breakout };
const W = 640;
const H = 340;
const STEP = 1000 / 60;

const loadBest = (key) => {
    try {
        return Number(localStorage.getItem(`errorGame.best.${key}`)) || 0;
    } catch {
        return 0;
    }
};
const saveBest = (key, v) => {
    try {
        localStorage.setItem(`errorGame.best.${key}`, String(v));
    } catch {
        // 保存できない環境では何もしない
    }
};

// 待機画面でロボが持つ小物（エラーコードごと）
function drawAccessory(c, code, x, y, f) {
    c.save();
    if (code === '403') {
        // カギ
        c.translate(x + 36, y - 4);
        c.strokeStyle = C.sub;
        c.lineWidth = 3;
        c.beginPath();
        c.arc(0, -6, 7, Math.PI, 0);
        c.stroke();
        c.fillStyle = C.sub;
        c.fillRect(-9, -6, 18, 14);
    } else if (code === '500') {
        // 煙
        c.fillStyle = C.light;
        for (let i = 0; i < 3; i++) {
            const p = (f * 0.6 + i * 20) % 60;
            c.globalAlpha = 1 - p / 60;
            c.beginPath();
            c.arc(x - 4 + Math.sin((f + i * 30) * 0.05) * 6, y - 36 - p, 5 + p / 8, 0, Math.PI * 2);
            c.fill();
        }
    } else {
        // 虫眼鏡
        c.translate(x + 34, y - 6);
        c.rotate(Math.sin(f * 0.08) * 0.3);
        c.strokeStyle = C.sub;
        c.lineWidth = 3;
        c.beginPath();
        c.arc(0, 0, 10, 0, Math.PI * 2);
        c.moveTo(7, 7);
        c.lineTo(16, 16);
        c.stroke();
    }
    c.restore();
}

export function mount(canvas) {
    const ctx = canvas.getContext('2d');
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    canvas.width = W * dpr;
    canvas.height = H * dpr;
    ctx.scale(dpr, dpr);

    const code = canvas.dataset.code || '404';
    const message = canvas.dataset.message || '';
    const statusEl = document.querySelector('[data-error-game-status]');
    const forced = new URLSearchParams(location.search).get('game'); // ?game=runner などで固定（確認用）

    const input = { left: false, right: false, pointerX: null, action: false };
    let mode = 'idle';
    let f = 0;
    let modeF = 0;
    let key = null;
    let lastKey = null;
    let game = null;
    let best = 0;
    let newRecord = false;

    const say = (text) => {
        if (statusEl) statusEl.textContent = text;
    };
    const setMode = (m) => {
        mode = m;
        modeF = 0;
    };

    const pick = () => {
        if (forced && GAMES[forced]) return forced;
        const keys = Object.keys(GAMES).filter((k) => k !== lastKey);
        return keys[Math.floor(Math.random() * keys.length)];
    };

    // ---------- 更新 ----------
    function step() {
        f++;
        modeF++;
        const act = input.action;
        input.action = false;

        if (mode === 'idle') {
            if (act) {
                setMode('roulette');
                say('ゲームを抽選しています');
            }
        } else if (mode === 'roulette') {
            if (modeF > 70) {
                key = pick();
                lastKey = key;
                game = GAMES[key].create(W, H, { code });
                best = loadBest(key);
                setMode('howto');
                say(`${GAMES[key].name}。${GAMES[key].help.join('。')}`);
            }
        } else if (mode === 'howto') {
            if (modeF > 100 || (act && modeF > 20)) setMode('play');
        } else if (mode === 'play') {
            game.update({ ...input, action: act });
            if (game.state !== 'play') {
                newRecord = game.score > best;
                if (newRecord) {
                    best = game.score;
                    saveBest(key, best);
                }
                setMode('result');
                const g = GAMES[key];
                say(`${game.state === 'clear' ? 'クリア' : 'ゲームオーバー'}。${g.scoreLabel} ${game.score}${g.unit}。スペースかタップでもう一度`);
            }
        } else if (mode === 'result') {
            if (act && modeF > 30) setMode('roulette');
        }
    }

    // ---------- 描画 ----------
    function drawIdle(c) {
        c.textAlign = 'center';
        c.textBaseline = 'alphabetic';
        c.fillStyle = C.text;
        c.font = font(56, 500);
        c.fillText(code, W / 2, 80);
        c.font = font(16);
        c.fillStyle = C.sub;
        c.fillText(message, W / 2, 112);

        const gy = H - 80;
        drawGround(c, gy + 34, f * 0.5, W);
        const rx = W / 2 + Math.sin(f * 0.015) * 120;
        drawRobot(c, rx, gy, f, { state: code === '500' ? 'dead' : 'idle' });
        drawAccessory(c, code, rx, gy, f);

        if (code !== '500') {
            c.fillStyle = C.sub;
            c.font = font(20, 500);
            c.fillText('?'.repeat((Math.floor(f / 40) % 3) + 1), rx, gy - 50);
        }
        if (Math.floor(f / 30) % 2 === 0) {
            c.font = font(13);
            c.fillText('スペース / タップでミニゲーム', W / 2, H - 14);
        }
    }

    function drawRoulette(c) {
        const names = Object.values(GAMES).map((g) => g.name);
        const idx = Math.floor(modeF / (4 + modeF / 12)) % names.length;
        c.textAlign = 'center';
        c.fillStyle = C.sub;
        c.font = font(14);
        c.fillText('ゲーム抽選中…', W / 2, 90);
        c.fillStyle = C.purple;
        c.font = font(28, 500);
        c.fillText(names[idx], W / 2, 140);
        const gy = H - 80;
        drawGround(c, gy + 34, 0, W);
        drawRobot(c, W / 2, gy - Math.abs(Math.sin(modeF * 0.25)) * 10, f, { state: 'up', lookX: Math.sin(modeF * 0.5) * 6 });
    }

    function drawHowto(c) {
        const g = GAMES[key];
        c.textAlign = 'center';
        c.fillStyle = C.purple;
        c.font = font(28, 500);
        c.fillText(g.name, W / 2, 110);
        c.fillStyle = C.sub;
        c.font = font(15);
        g.help.forEach((line, i) => c.fillText(line, W / 2, 150 + i * 26));
        c.font = font(12);
        c.fillText(`ベスト ${best}${g.unit}`, W / 2, 222);
        const gy = H - 70;
        drawRobot(c, W / 2, gy, f, { state: 'idle', scale: 0.8 });
    }

    function drawResult(c) {
        game.draw(c);
        c.fillStyle = 'rgba(255, 255, 255, 0.86)';
        c.fillRect(0, 0, W, H);
        const g = GAMES[key];
        const clear = game.state === 'clear';
        c.textAlign = 'center';
        c.fillStyle = clear ? C.teal : C.text;
        c.font = font(24, 500);
        c.fillText(clear ? 'エラーをやっつけた！' : g.overText, W / 2, 110);
        c.fillStyle = C.sub;
        c.font = font(15);
        c.fillText(`${g.scoreLabel} ${game.score}${g.unit}  /  ベスト ${best}${g.unit}`, W / 2, 146);
        if (newRecord) {
            c.fillStyle = C.coral;
            c.font = font(13, 500);
            c.fillText('ベスト更新！', W / 2, 172);
        }
        if (modeF > 30) {
            c.fillStyle = C.sub;
            c.font = font(13);
            c.fillText('スペース / タップでもう一度（別のゲームが出るかも）', W / 2, 206);
        }
    }

    function render() {
        ctx.clearRect(0, 0, W, H);
        if (mode === 'idle') drawIdle(ctx);
        else if (mode === 'roulette') drawRoulette(ctx);
        else if (mode === 'howto') drawHowto(ctx);
        else if (mode === 'play') {
            game.draw(ctx);
            ctx.textAlign = 'right';
            ctx.fillStyle = C.sub;
            ctx.font = font(12);
            ctx.fillText(`ベスト ${best}`, W - 12, H - 10);
        } else drawResult(ctx);
    }

    // ---------- ループ（どの端末でも同じ速さになるよう 60fps 固定で更新） ----------
    let acc = 0;
    let prev = performance.now();
    function loop(now) {
        acc += Math.min(100, now - prev);
        prev = now;
        while (acc >= STEP) {
            step();
            acc -= STEP;
        }
        render();
        requestAnimationFrame(loop);
    }

    // ---------- 入力 ----------
    const isTyping = (el) => el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable);

    window.addEventListener('keydown', (e) => {
        if (isTyping(e.target)) return;
        if (e.code === 'Space') {
            e.preventDefault();
            if (!e.repeat) input.action = true;
        } else if (e.key === 'ArrowLeft') {
            e.preventDefault();
            input.left = true;
            input.pointerX = null;
        } else if (e.key === 'ArrowRight') {
            e.preventDefault();
            input.right = true;
            input.pointerX = null;
        }
    });
    window.addEventListener('keyup', (e) => {
        if (e.key === 'ArrowLeft') input.left = false;
        if (e.key === 'ArrowRight') input.right = false;
    });

    const toX = (e) => {
        const r = canvas.getBoundingClientRect();
        return ((e.clientX - r.left) * W) / r.width;
    };
    canvas.addEventListener('pointerdown', (e) => {
        input.action = true;
        input.pointerX = toX(e);
    });
    canvas.addEventListener('pointermove', (e) => {
        if (e.pointerType === 'mouse' || e.buttons) input.pointerX = toX(e);
    });

    say(`${code}。${message}。スペースキーかタップでミニゲームが遊べます`);
    requestAnimationFrame(loop);
}

const el = document.getElementById('error-game');
if (el) mount(el);
