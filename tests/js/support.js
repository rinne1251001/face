// JavaScript のテストで使う道具（ブラウザの部品の代わり・サーバーの代わり・時計）
import { IDBFactory } from 'fake-indexeddb';
import { vi } from 'vitest';

export const OWNER = 'teacher:5';
export const PAGE = 'https://face.test/teacher/subjects/7/checkin?period=1';

const realSetTimeout = globalThis.setTimeout; // 時計を止めている間も、IndexedDB と暗号化が進むのを待つため
const tick = () => new Promise((resolve) => { realSetTimeout(resolve, 1); });

// ブラウザの部品と時計を用意する（テストごとに、空のデータベースから始める）
export function setUpBrowser(now) {
    vi.useFakeTimers({ now: new Date(now), toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    vi.spyOn(Math, 'random').mockReturnValue(0.5); // 送り直しの間隔を、ずらさない（1秒 → 2秒 → 4秒 …）
    vi.stubGlobal('window', globalThis);
    vi.stubGlobal('location', new URL(PAGE));
    vi.stubGlobal('document', { querySelector: () => ({ content: 'csrf-token' }) });
    vi.stubGlobal('indexedDB', new IDBFactory());
}

export function tearDownBrowser() {
    vi.clearAllTimers();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
}

// 画面を開く（読み込み直す）：モジュールを読み込み直して、保存する場所を決める。データベースの中身は残る
export async function openPage({ owner = OWNER, serverOffsetMs = 0 } = {}) {
    vi.resetModules();
    const store = await import('../../resources/js/checkin-outbox.js');
    const { CheckinQueue } = await import('../../resources/js/checkin-queue.js');
    store.configure({ owner, timeZone: 'Asia/Tokyo' });

    const clock = { serverOffsetMs }; // サーバーの時計 − 端末の時計
    const seen = { status: [], counts: null, delayed: [] };
    const queue = new CheckinQueue({
        serverNowMs: () => Date.now() + clock.serverOffsetMs,
        onStatus: (text) => seen.status.push(text),
        onCounts: (counts) => { seen.counts = counts; },
        onDelayed: (r) => seen.delayed.push(r),
    });

    return { ...store, queue, clock, seen };
}

// サーバーの代わり：reply(受け取った中身, 通信) が返したものを返す。sent に、受け取った順に残る（画面が開けるかの確認 HEAD は heads）
//   返せるもの … Response ／ Error（回線が切れている）
export function serveWith(reply) {
    const server = { reply, sent: [], heads: 0, up: true };
    vi.stubGlobal('fetch', async (url, options) => {
        if (options.method === 'HEAD') {
            server.heads++;
            return new Response(null, { status: server.up ? 200 : 500 });
        }
        const body = JSON.parse(options.body);
        server.sent.push({ url, ...body });
        const r = server.reply(body);
        if (r instanceof Error) throw r;
        return r;
    });

    return server;
}

export const json = (data, status = 200, headers = {}) => new Response(JSON.stringify(data), { status, headers });
export const recorded = () => json({ result: 'recorded', status_label: '出席' });
export const offline = () => new TypeError('Failed to fetch');

// 送り直しの待ち時間を早送りしながら、終わるのを待つ
//   そのあとの、5秒ごとの自動の送り直しは止める（自分で flush() を呼ぶ）。keepFlushing が true なら、止めない
export async function settle(promise, { keepFlushing = false } = {}) {
    let done = false;
    const finished = promise.finally(() => { done = true; });
    finished.catch(() => { }); // 失敗は、呼んだ側で受け取る
    while (!done) {
        await tick();
        if (!done && vi.getTimerCount() > 0) vi.advanceTimersToNextTimer();
    }
    if (!keepFlushing) {
        const now = Date.now();
        vi.clearAllTimers();
        vi.setSystemTime(now); // clearAllTimers() は、時計もはじめに戻すので、入れ直す
    }

    return finished;
}

// 時計を進める（自動の送り直しは、時間がくれば動く）
export async function pass(ms) {
    for (let left = ms; left > 0; left -= 1000) {
        vi.advanceTimersByTime(Math.min(1000, left));
        for (let i = 0; i < 10; i++) await tick();
    }
}
