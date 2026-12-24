// 受付の送信・送り直し（resources/js/checkin-queue.js）
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { json, offline, openPage, pass, recorded, serveWith, settle, setUpBrowser, tearDownBrowser } from './support.js';

const NOW = '2026-12-16T08:50:00+09:00';
const CARD = '/card';
const MINUTE = 60000;

beforeEach(() => {
    setUpBrowser(NOW);
    vi.spyOn(console, 'warn').mockImplementation(() => { });
});
afterEach(tearDownBrowser);

const iso = (ms = Date.now()) => new Date(ms).toISOString();
const touch = (idm = 'A') => ({ idm, card_only: true, captured_at: iso() });

// 回線が切れている間に受け付けた分を、端末にためておく（1分おき。送るのは flush() から）
async function saveOffline(page, server, idms) {
    const reply = server.reply;
    server.reply = offline;
    for (const idm of idms) {
        expect((await settle(page.queue.postWithRetry(CARD, touch(idm), { queue: true }))).result).toBe('queued');
        vi.setSystemTime(Date.now() + MINUTE);
    }
    server.reply = reply;
    server.sent = [];
}

const idmsOf = (server) => server.sent.map((s) => s.idm);
const waiting = async (page) => (await page.outbox.all()).sort((a, b) => a.created_at - b.created_at).map((i) => i.body.idm);
const reasons = async (page) => (await page.failed.all()).map((e) => [e.result, e.message]);

// ---------- 受付の場での送信 ----------

test('届いたら、端末には残さない', async () => {
    const page = await openPage();
    const server = serveWith(recorded);
    const r = await settle(page.queue.postWithRetry(CARD, touch(), { queue: true }));

    expect(r.result).toBe('recorded');
    expect(server.sent).toEqual([{ url: CARD, idm: 'A', card_only: true, captured_at: iso(Date.parse(NOW)), sent_at: iso(Date.parse(NOW)), request_id: expect.any(String) }]);
    expect(await page.outbox.count()).toBe(0);
});

test('送る前に、端末に保存してある（返事を待っている間にページが閉じても、なくならない）', async () => {
    const page = await openPage();
    let saved = null;
    serveWith(() => recorded());
    const fetching = globalThis.fetch;
    vi.stubGlobal('fetch', async (...args) => {
        saved = await page.outbox.count();
        return fetching(...args);
    });
    await settle(page.queue.postWithRetry(CARD, touch(), { queue: true }));
    expect(saved).toBe(1);
});

test('回線が切れたら、その場で1回だけ送り直し、だめなら端末に保存する。つながったら、同じ request_id で自動で送る', async () => {
    const page = await openPage();
    const server = serveWith(offline);
    expect((await settle(page.queue.postWithRetry(CARD, touch(), { queue: true }), { keepFlushing: true })).result).toBe('queued');
    expect(server.sent).toHaveLength(2);
    expect(page.seen.status).toEqual(['通信が不安定です。もう一度送っています…']);
    expect(page.queue.pendingCount).toBe(1);

    server.reply = recorded;
    await pass(6000); // 5秒ごとに調べる
    expect(server.sent).toHaveLength(3);
    const [first, , last] = server.sent;
    expect([last.request_id, last.captured_at]).toEqual([first.request_id, first.captured_at]);
    expect(page.seen.delayed).toEqual([{ result: 'recorded', status_label: '出席' }]);
    expect([page.queue.pendingCount, page.seen.counts]).toEqual([0, { pending: 0, failed: 0 }]);
});

test.each([
    ['HTML（フィルターの画面）', () => new Response('<html>ログイン</html>')],
    ['途中で切れた JSON', () => new Response('{"result":"reco')],
    ['result がない JSON（プロキシの返事）', () => json({ ok: true })],
])('200 でも、読めない返事は届いていないとみなす：%s', async (_, reply) => {
    const page = await openPage();
    serveWith(reply);
    expect((await settle(page.queue.postWithRetry(CARD, touch(), { queue: true }))).result).toBe('queued');
    expect(await waiting(page)).toEqual(['A']);
});

test('入力の誤り（422）は、送り直さない・残さない', async () => {
    const page = await openPage();
    const server = serveWith(() => json({ message: '入校証の番号が正しくありません。' }, 422));
    await expect(settle(page.queue.postWithRetry(CARD, touch(), { queue: true }))).rejects.toMatchObject({ status: 422, message: '入校証の番号が正しくありません。' });
    expect(server.sent).toHaveLength(1);
    expect(await page.outbox.count()).toBe(0);
});

test.each([401, 419])('ログインが切れていたら（%i）、保存したまま、ログインし直したあとで送る', async (status) => {
    const page = await openPage();
    const server = serveWith(() => json({ message: 'Unauthenticated.' }, status));
    await expect(settle(page.queue.postWithRetry(CARD, touch(), { queue: true }))).rejects.toMatchObject({ status });
    expect(server.sent).toHaveLength(1);

    vi.setSystemTime(Date.now() + MINUTE);
    await page.queue.flush();
    expect(page.queue.loginExpired).toBe(true);
    expect(await waiting(page)).toEqual(['A']);

    server.reply = recorded;
    const reopened = await openPage();
    await reopened.queue.flush();
    expect(await reopened.outbox.count()).toBe(0);
});

test('入校証の持ち主を調べるだけの送信は、保存しないで、エラーにする', async () => {
    const page = await openPage();
    const server = serveWith(offline);
    await expect(settle(page.queue.postWithRetry(CARD, touch()))).rejects.toThrow('サーバーにつながりませんでした。');
    expect(server.sent).toHaveLength(2);
    expect(await page.outbox.count()).toBe(0);
});

test('Retry-After が長ければ、その場では送り直さず、その時間より早くは送らない', async () => {
    const page = await openPage();
    const server = serveWith(() => json({ message: '混み合っています。' }, 503, { 'Retry-After': '30' }));
    expect((await settle(page.queue.postWithRetry(CARD, touch(), { queue: true }))).result).toBe('queued');
    expect(server.sent).toHaveLength(1);

    server.reply = recorded;
    vi.setSystemTime(Date.now() + 29000);
    await page.queue.flush();
    expect(server.sent).toHaveLength(1);
    vi.setSystemTime(Date.now() + 1000);
    await page.queue.flush();
    expect(server.sent).toHaveLength(2);
});

// ---------- 時刻 ----------

test('sent_at は、かざした時刻に、送るまでにたった時間を足したもの（あとで時計のずれを測り直しても、変わらない）', async () => {
    const page = await openPage({ serverOffsetMs: 10 * MINUTE }); // 端末の時計が10分遅れている
    const server = serveWith(recorded);
    server.reply = offline;
    const capturedAt = iso(Date.now() + 10 * MINUTE - 3000); // かざしてから、顔を撮るのに3秒かかった
    await settle(page.queue.postWithRetry(CARD, { idm: 'A', captured_at: capturedAt }, { queue: true }));
    const savedAt = Date.parse(NOW);

    server.reply = recorded;
    page.clock.serverOffsetMs = 0; // 時計を合わせ直した
    vi.setSystemTime(savedAt + 5 * MINUTE);
    await page.queue.flush();
    const { captured_at, sent_at } = server.sent.at(-1);
    expect(captured_at).toBe(capturedAt);
    expect(Date.parse(sent_at) - Date.parse(captured_at)).toBe(5 * MINUTE + 3000);
});

test('その日のうちに送れなかった受付は、送らずに「記録されなかった受付」にする', async () => {
    const page = await openPage();
    const server = serveWith(recorded);
    await saveOffline(page, server, ['A']);
    vi.setSystemTime(new Date('2026-12-17T00:00:00+09:00'));
    await page.queue.flush();

    expect(server.sent).toEqual([]);
    expect(await page.outbox.count()).toBe(0);
    expect(await reasons(page)).toEqual([['expired', '']]);
});

// ---------- ためておいた分をあとから送る ----------

test('古い順に送る。受付の場で送っている途中の受付は、二重に送らない', async () => {
    const page = await openPage();
    const server = serveWith(recorded);
    await saveOffline(page, server, ['A', 'B', 'C']);

    let reply;
    const waitingReply = new Promise((resolve) => { reply = resolve; });
    server.reply = () => waitingReply; // 返事を待っている
    const sending = page.queue.postWithRetry(CARD, touch('D'), { queue: true });
    await vi.waitFor(() => expect(idmsOf(server)).toEqual(['D']));
    server.reply = recorded;
    await page.queue.flush();
    expect(idmsOf(server)).toEqual(['D', 'A', 'B', 'C']);
    reply(recorded());
    await settle(sending);
    expect(await page.outbox.count()).toBe(0);
});

test('記録にならなかった返事と、断られた受付は、理由を付けて残す（特徴量と IDm は残さない）', async () => {
    const page = await openPage();
    const server = serveWith((body) => ({
        A: () => json({ result: 'paused', message: '受付を一時停止しています。' }),
        B: () => json({ message: 'この受付は、もう別の内容で届いています。' }, 409),
        C: () => json({ result: 'already' }),
    })[body.idm]());
    await saveOffline(page, server, ['A', 'B', 'C']);
    await page.queue.flush();

    expect(await page.outbox.count()).toBe(0);
    expect((await reasons(page)).sort()).toEqual([['error', 'この受付は、もう別の内容で届いています。'], ['paused', '受付を一時停止しています。']]);
    for (const entry of await page.failed.all()) {
        expect(Object.keys(entry).sort()).toEqual(['captured_at', 'day', 'failed_at', 'kind', 'message', 'request_id', 'result']);
        expect(entry.kind).toBe('card');
    }
});

test.each([
    ['返事がない', offline],
    ['503', () => json({}, 503)],
    ['429', () => json({}, 429)],
])('つながらない・混み合っているとき（%s）は、1件で止めて、全部を次の機会にまわす', async (_, reply) => {
    const page = await openPage();
    const server = serveWith(reply);
    await saveOffline(page, server, ['A', 'B', 'C']);
    await page.queue.flush();
    expect(idmsOf(server)).toEqual(['A']);
    await page.queue.flush(); // 止めている間は送らない
    expect(idmsOf(server)).toEqual(['A']);
    expect(await waiting(page)).toEqual(['A', 'B', 'C']);
});

test('1件だけが 500 になるときは、後にまわして、ほかを先に送る。8回続いたら、あきらめて残す', async () => {
    const page = await openPage();
    const server = serveWith((body) => (body.idm === 'A' ? json({ message: 'Server Error' }, 500) : recorded()));
    await saveOffline(page, server, ['A', 'B', 'C']);
    await page.queue.flush();
    expect(idmsOf(server)).toEqual(['A', 'B', 'C']);
    expect(await waiting(page)).toEqual(['A']);

    // はじめの1回は、すぐ前の送信（C の受付の場）が回線切れだったので数えない。このあとの7回は数えて、まだ残っている
    for (let i = 0; i < 7; i++) {
        vi.setSystemTime(Date.now() + 2 * MINUTE);
        await page.queue.flush();
    }
    expect([await waiting(page), server.heads]).toEqual([['A'], 0]);
    vi.setSystemTime(Date.now() + 2 * MINUTE);
    server.up = false;
    await page.queue.flush();
    expect([await waiting(page), server.heads]).toEqual([['A'], 1]); // サーバーが動いていなければ、あきらめない
    vi.setSystemTime(Date.now() + 2 * MINUTE);
    server.up = true;
    await page.queue.flush();
    expect(await waiting(page)).toEqual([]);
    expect(await reasons(page)).toEqual([['error', 'サーバーのエラーが続いたため、送れませんでした（Server Error）。']]);
    expect(page.seen.delayed.at(-1).result).toBe('error');
});

test('どれも 500 になるとき（データベースが止まっているなど）は、3件で止めて、あきらめる回数に数えない', async () => {
    const page = await openPage();
    const server = serveWith(() => json({ message: 'Server Error' }, 500));
    await saveOffline(page, server, ['A', 'B', 'C', 'D', 'E']);
    await page.queue.flush();
    expect(idmsOf(server)).toEqual(['A', 'B', 'C']);

    for (let i = 0; i < 20; i++) {
        vi.setSystemTime(Date.now() + 2 * MINUTE);
        await page.queue.flush();
    }
    expect(await waiting(page)).toEqual(['A', 'B', 'C', 'D', 'E']);
    expect(await page.failed.count()).toBe(0);

    server.reply = recorded; // 直ったら、全部送れる
    vi.setSystemTime(Date.now() + 2 * MINUTE);
    await page.queue.flush();
    expect(await page.outbox.count()).toBe(0);
});

test('送り直しの間隔は、延ばしていく（長くても1分）', async () => {
    const page = await openPage();
    const server = serveWith(offline);
    await saveOffline(page, server, ['A']);
    const waits = [];
    for (let i = 0; i < 6; i++) {
        const [item] = await page.outbox.all();
        vi.setSystemTime(Math.max(Date.now(), item.next_at));
        const at = Date.now();
        await page.queue.flush();
        waits.push((await page.outbox.all())[0].next_at - at);
    }
    expect(waits).toEqual([8000, 16000, 32000, 60000, 60000, 60000]);
});
