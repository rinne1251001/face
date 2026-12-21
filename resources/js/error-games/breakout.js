// 案C：エラーコードブロック崩し（エラーコードの数字がブロックになる）
import { C, font, rr, clamp, drawRobot, drawLives } from './robot';

// 5×7 ドットの数字
const DIGITS = {
    0: ['01110', '10001', '10001', '10001', '10001', '10001', '01110'],
    1: ['00100', '01100', '00100', '00100', '00100', '00100', '01110'],
    2: ['01110', '10001', '00001', '00010', '00100', '01000', '11111'],
    3: ['11110', '00001', '00001', '01110', '00001', '00001', '11110'],
    4: ['10010', '10010', '10010', '11111', '00010', '00010', '00010'],
    5: ['11111', '10000', '11110', '00001', '00001', '10001', '01110'],
    6: ['00110', '01000', '10000', '11110', '10001', '10001', '01110'],
    7: ['11111', '00001', '00010', '00100', '01000', '01000', '01000'],
    8: ['01110', '10001', '10001', '01110', '10001', '10001', '01110'],
    9: ['01110', '10001', '10001', '01111', '00001', '00010', '01100'],
};

export default {
    name: 'ブロック崩し',
    help: ['← → キー / ドラッグで移動', 'スペース / タップでボール発射'],
    scoreLabel: '壊した数',
    unit: '個',
    overText: 'エラーはしぶとかった…',

    create(W, H, { code = '404' } = {}) {
        const S = 18;
        const GAP = 2;
        const chars = (/^\d{1,4}$/.test(code) ? code : '404').split('');
        const cw = 5 * (S + GAP);
        const space = 28;
        const total = chars.length * cw + (chars.length - 1) * space;
        const ox = (W - total) / 2;

        const bricks = [];
        chars.forEach((ch, i) => {
            DIGITS[ch].forEach((row, r) => {
                [...row].forEach((bit, col) => {
                    if (bit === '1') {
                        bricks.push({ x: ox + i * (cw + space) + col * (S + GAP), y: 44 + r * (S + GAP), alive: true });
                    }
                });
            });
        });

        const PY = H - 40; // トレイの基準位置
        const R = 7;
        let px = W / 2;
        let bx = px;
        let by = PY - 41;
        let vx = 0;
        let vy = 0;
        let f = 0;

        const g = {
            state: 'play',
            score: 0,
            life: 3,

            update(input) {
                f++;
                if (input.left) px -= 8;
                if (input.right) px += 8;
                if (input.pointerX != null) px += (input.pointerX - px) * 0.4;
                px = clamp(px, 44, W - 44);

                if (vy === 0) {
                    bx = px;
                    by = PY - 34 - R;
                    if (input.action) {
                        vy = -6;
                        vx = (Math.random() - 0.5) * 6;
                    }
                    return;
                }

                bx += vx;
                by += vy;
                if (bx < R) {
                    bx = R;
                    vx = Math.abs(vx);
                }
                if (bx > W - R) {
                    bx = W - R;
                    vx = -Math.abs(vx);
                }
                if (by < R) {
                    by = R;
                    vy = Math.abs(vy);
                }

                // トレイで跳ね返す（端で打つと角度がつく）
                if (vy > 0 && by + R > PY - 34 && by < PY - 24 && Math.abs(bx - px) < 50) {
                    vy = -Math.abs(vy);
                    vx = clamp((bx - px) / 8, -7, 7);
                }

                for (const b of bricks) {
                    if (!b.alive) continue;
                    if (bx + R > b.x && bx - R < b.x + S && by + R > b.y && by - R < b.y + S) {
                        b.alive = false;
                        g.score++;
                        const ovX = Math.min(bx + R - b.x, b.x + S - (bx - R));
                        const ovY = Math.min(by + R - b.y, b.y + S - (by - R));
                        if (ovX < ovY) vx = -vx;
                        else vy = -vy;
                        break;
                    }
                }

                if (g.score === bricks.length) {
                    g.state = 'clear';
                } else if (by > H + 10) {
                    g.life--;
                    vx = 0;
                    vy = 0;
                    if (g.life <= 0) g.state = 'over';
                }
            },

            draw(c) {
                c.fillStyle = C.coral;
                for (const b of bricks) {
                    if (!b.alive) continue;
                    rr(c, b.x, b.y, S, S, 3);
                    c.fill();
                }

                c.fillStyle = C.lilac;
                c.beginPath();
                c.arc(bx, by, R, 0, Math.PI * 2);
                c.fill();

                c.fillStyle = C.teal;
                rr(c, px - 44, PY - 34, 88, 8, 4);
                c.fill();
                drawRobot(c, px, PY + 4, f, {
                    state: g.state === 'over' ? 'dead' : 'up',
                    lookX: clamp((bx - px) / 20, -5, 5),
                    scale: 0.8,
                });

                c.textBaseline = 'alphabetic';
                c.textAlign = 'left';
                c.fillStyle = C.sub;
                c.font = font(13);
                c.fillText(`残り ${bricks.length - g.score}`, 12, 24);
                drawLives(c, W - 120, 19, Math.max(0, g.life));

                if (vy === 0 && g.state === 'play') {
                    c.textAlign = 'center';
                    c.fillText('スペース / タップで発射', W / 2, H / 2 + 40);
                }
            },
        };
        return g;
    },
};
