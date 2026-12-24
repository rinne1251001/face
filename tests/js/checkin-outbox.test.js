// 受付を端末にためておく場所（resources/js/checkin-outbox.js）
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { openPage, OWNER, setUpBrowser, tearDownBrowser } from './support.js';

const NOW = '2026-12-16T08:50:00+09:00';

beforeEach(() => setUpBrowser(NOW));
afterEach(tearDownBrowser);

const item = (id, extra = {}) => ({
    request_id: id, url: '/checkin', body: { idm: '0123456789ABCDEF', embedding: [0.125, 0.25] },
    created_at: Date.now(), day: '2026-12-16', attempts: 0, next_at: Date.now(), page: '/teacher/subjects/7/checkin', ...extra,
});

// データベースにそのまま入っている行
function rawRows(owner, storeName) {
    return new Promise((resolve, reject) => {
        const open = indexedDB.open(`face-checkin:${owner}`, 1);
        open.onerror = () => reject(open.error);
        open.onsuccess = () => {
            const all = open.result.transaction(storeName).objectStore(storeName).getAll();
            all.onsuccess = () => { open.result.close(); resolve(all.result); };
        };
    });
}

test('保存した受付は、ページを読み込み直しても、同じ中身で残っている', async () => {
    const saved = item('a', { lead: 1200, server_errors: 2 });
    await (await openPage()).outbox.put(saved);

    const page = await openPage();
    expect(await page.outbox.count()).toBe(1);
    expect(await page.outbox.all()).toEqual([saved]);
    await page.outbox.remove('a');
    expect(await page.outbox.count()).toBe(0);
});

test('特徴量と IDm は、暗号化して保存する（鍵は取り出せない）', async () => {
    const page = await openPage();
    await page.outbox.put(item('a'));

    const [row] = await rawRows(OWNER, 'outbox');
    expect(Object.keys(row).sort()).toEqual(['attempts', 'created_at', 'day', 'next_at', 'page', 'request_id', 'sealed']);
    expect(new TextDecoder('latin1').decode(row.sealed.data)).not.toMatch(/0123456789ABCDEF|embedding|0\.125/);
    const [{ key }] = (await rawRows(OWNER, 'keys')).filter((k) => k.id === 'outbox');
    expect(key.extractable).toBe(false);
    await expect(crypto.subtle.exportKey('raw', key)).rejects.toThrow();
});

test('だれの分かごとに分かれていて、ログアウトで消えるのは、その人の分だけ', async () => {
    await (await openPage({ owner: 'teacher:5' })).outbox.put(item('a'));
    const other = await openPage({ owner: 'teacher:6' });
    expect(await other.outbox.count()).toBe(0);
    await other.outbox.put(item('b'));

    await other.deleteCheckinStore('teacher:6');
    expect(await (await openPage({ owner: 'teacher:6' })).outbox.count()).toBe(0);
    expect(await (await openPage({ owner: 'teacher:5' })).outbox.count()).toBe(1);
});

test('鍵が変わって読めなくなった受付は、消して、ほかの受付は読む', async () => {
    const page = await openPage();
    await page.outbox.put(item('a'));
    await page.outbox.put(item('b'));
    const [row] = await rawRows(OWNER, 'outbox');
    row.sealed.data = row.sealed.data.slice(1);
    await new Promise((resolve) => {
        const open = indexedDB.open(`face-checkin:${OWNER}`, 1);
        open.onsuccess = () => {
            const tx = open.result.transaction('outbox', 'readwrite');
            tx.objectStore('outbox').put(row);
            tx.oncomplete = () => { open.result.close(); resolve(); };
        };
    });

    expect((await page.outbox.all()).map((i) => i.request_id)).toEqual(['b']);
    expect(await page.outbox.count()).toBe(1);
});

test('IndexedDB も暗号化も使えないブラウザでは、ページを開いている間だけ、メモリにためる', async () => {
    vi.stubGlobal('indexedDB', { open: () => { throw new Error('SecurityError'); }, deleteDatabase: () => { throw new Error('SecurityError'); } });
    const page = await openPage();
    await page.outbox.put(item('a'));
    await page.failed.put({ request_id: 'x', failed_at: Date.now(), result: 'closed' });
    expect((await page.outbox.all()).map((i) => i.body.idm)).toEqual(['0123456789ABCDEF']);
    expect([await page.outbox.count(), await page.failed.count()]).toEqual([1, 1]);

    expect(await (await openPage()).outbox.count()).toBe(0); // 読み込み直すと消える
});

test('記録されなかった受付は、新しい順に出し、残しておく時間を過ぎたら消す', async () => {
    const { failed } = await openPage();
    await failed.put({ request_id: 'old', failed_at: 1000, result: 'closed' });
    await failed.put({ request_id: 'new', failed_at: 5000, result: 'expired' });
    expect((await failed.all()).map((e) => e.request_id)).toEqual(['new', 'old']);

    await failed.prune(6000, 4000);
    expect((await failed.all()).map((e) => e.request_id)).toEqual(['new']);
    await failed.clear();
    expect(await failed.count()).toBe(0);
});

test('使い捨ての値は、期限の近いものから1回だけ使い、期限が近すぎるものは使わない', async () => {
    const { challengeStore } = await openPage();
    const at = (seconds) => new Date(Date.now() + seconds * 1000).toISOString();
    await challengeStore.receive([
        { nonce: 'later', action: 'nod', expires_at: at(600) },
        { nonce: 'sooner', action: 'turn', expires_at: at(300) },
        { nonce: 'closing', action: 'nod', expires_at: at(30) },
    ]);

    expect(await challengeStore.usableCount(Date.now(), 60000)).toBe(2);
    expect((await challengeStore.take(Date.now(), 60000)).nonce).toBe('sooner');
    expect((await challengeStore.take(Date.now(), 60000)).nonce).toBe('later');
    expect(await challengeStore.take(Date.now(), 60000)).toBeNull();
});

test('補充のキーは、返事が届くまで同じものを使う（読み込み直しても）', async () => {
    const batch = await (await openPage()).challengeStore.pendingBatch();
    const { challengeStore } = await openPage();
    expect(await challengeStore.pendingBatch()).toBe(batch);

    await challengeStore.receive([]);
    expect(await challengeStore.pendingBatch()).not.toBe(batch);
});

test('「その日」は、サーバーのタイムゾーンで数える', async () => {
    const { dayOf } = await openPage();
    expect(dayOf(Date.parse('2026-12-15T14:59:59Z'))).toBe('2026-12-15'); // 日本時間 23:59:59
    expect(dayOf(Date.parse('2026-12-15T15:00:00Z'))).toBe('2026-12-16');
});
