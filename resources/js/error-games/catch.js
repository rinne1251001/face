// 案B：出席チェックキャッチ（←→ / ドラッグで移動）
import { C, font, rr, clamp, drawRobot, drawGround, drawLives } from './robot';

function drawItem(c, o, f) {
    c.save();
    c.translate(o.x, o.y);
    c.rotate(Math.sin(f * 0.05 + o.x) * 0.2);
    c.fillStyle = o.good ? C.teal : C.coral;
    rr(c, -16, -16, 32, 32, 6);
    c.fill();
    c.strokeStyle = C.white;
    c.lineWidth = 4;
    c.lineCap = 'round';
    c.lineJoin = 'round';
    c.beginPath();
    if (o.good) {
        c.moveTo(-8, 0);
        c.lineTo(-2, 7);
        c.lineTo(9, -7);
    } else {
        c.moveTo(-7, -7);
        c.lineTo(7, 7);
        c.moveTo(7, -7);
        c.lineTo(-7, 7);
    }
    c.stroke();
    c.restore();
}

export default {
    name: '出席チェックキャッチ',
    help: ['← → キー / ドラッグで移動', '✓を受け止めて、✕は避けよう'],
    scoreLabel: '出席',
    unit: '人',
    overText: '出席確認、終了です',

    create(W, H) {
        const GY = H - 74;
        let rx = W / 2;
        let items = [];
        let spd = 2.5;
        let spawn = 20;
        let f = 0;

        const g = {
            state: 'play',
            score: 0,
            life: 3,

            update(input) {
                f++;
                if (input.left) rx -= 7;
                if (input.right) rx += 7;
                if (input.pointerX != null) rx += (input.pointerX - rx) * 0.35;
                rx = clamp(rx, 40, W - 40);

                if (--spawn <= 0) {
                    items.push({
                        x: 30 + Math.random() * (W - 60),
                        y: -20,
                        good: Math.random() > 0.3,
                        v: spd + Math.random() * 1.5,
                    });
                    spawn = Math.max(18, 45 - g.score);
                }

                for (const o of items) {
                    o.y += o.v;
                    if (o.done) continue;
                    if (o.y > GY - 60 && o.y < GY - 26 && Math.abs(o.x - rx) < 46) {
                        o.done = true;
                        if (o.good) {
                            g.score++;
                            spd += 0.08;
                        } else {
                            g.life--;
                        }
                    } else if (o.y > GY + 34) {
                        o.done = true;
                        if (o.good) g.life--;
                    }
                }
                items = items.filter((o) => !o.done && o.y < H + 20);
                if (g.life <= 0) g.state = 'over';
            },

            draw(c) {
                for (const o of items) drawItem(c, o, f);
                drawGround(c, GY + 34, 0, W);

                // トレイ
                c.strokeStyle = C.teal;
                c.lineWidth = 4;
                c.beginPath();
                c.moveTo(rx - 38, GY - 36);
                c.lineTo(rx - 38, GY - 46);
                c.moveTo(rx + 38, GY - 36);
                c.lineTo(rx + 38, GY - 46);
                c.stroke();
                c.fillStyle = C.gray;
                c.fillRect(rx - 42, GY - 38, 84, 5);

                drawRobot(c, rx, GY, f, { state: g.state === 'over' ? 'dead' : 'up', lookX: 0 });

                c.textAlign = 'left';
                c.textBaseline = 'alphabetic';
                c.fillStyle = C.sub;
                c.font = font(13);
                c.fillText(`出席 ${g.score}人`, 12, 24);
                drawLives(c, W - 120, 19, Math.max(0, g.life));
            },
        };
        return g;
    },
};
