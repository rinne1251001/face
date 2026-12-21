// 案A：404ランナー（スペース / タップでジャンプ）
import { C, font, rr, drawRobot, drawGround } from './robot';

export default {
    name: '404ランナー',
    help: ['スペース / タップでジャンプ', '404ブロックを飛び越えよう'],
    scoreLabel: 'スコア',
    unit: '',
    overText: 'ページも見つからず、ゲームオーバー',

    create(W, H) {
        const GY = H - 80; // ロボの中心の高さ（足元は GY + 34）
        const RX = 90;
        let y = 0;
        let vy = 0;
        let obs = [];
        let dist = 0;
        let speed = 5;
        let spawn = 40;
        let f = 0;

        const g = {
            state: 'play',
            get score() {
                return Math.floor(dist);
            },

            update(input) {
                f++;
                if (input.action && y === 0) vy = -14;
                vy += 0.8;
                y += vy;
                if (y > 0) {
                    y = 0;
                    vy = 0;
                }

                if (--spawn <= 0) {
                    obs.push({ x: W + 20, w: 34 + Math.random() * 16, h: 30 + Math.random() * 26 });
                    spawn = Math.max(35, 55 + Math.random() * 50 - speed * 2);
                }
                for (const o of obs) o.x -= speed;
                obs = obs.filter((o) => o.x > -60);

                dist += 0.15;
                speed = 5 + dist / 60;

                const feet = GY + y + 34;
                for (const o of obs) {
                    const top = GY + 34 - o.h;
                    if (RX + 18 > o.x && RX - 18 < o.x + o.w && feet > top + 4) {
                        g.state = 'over';
                    }
                }
            },

            draw(c) {
                drawGround(c, GY + 34, f * speed, W);
                for (const o of obs) {
                    c.fillStyle = C.coral;
                    rr(c, o.x, GY + 34 - o.h, o.w, o.h, 4);
                    c.fill();
                    c.fillStyle = C.white;
                    c.font = font(12, 500);
                    c.textAlign = 'center';
                    c.textBaseline = 'middle';
                    c.fillText('404', o.x + o.w / 2, GY + 34 - o.h / 2);
                }
                drawRobot(c, RX, GY + y, f, { state: g.state === 'over' ? 'dead' : y < 0 ? 'jump' : 'run' });

                c.textAlign = 'left';
                c.textBaseline = 'alphabetic';
                c.fillStyle = C.sub;
                c.font = font(13);
                c.fillText(`スコア ${g.score}`, 12, 24);
            },
        };
        return g;
    },
};
