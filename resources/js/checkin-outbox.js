// 出席受付の送信を、端末（IndexedDB）にためておく
//   回線が切れても、受付の送信（request_id・captured_at・送る中身）を消さずに残し、つながったら送り直す
//   ・送り直しても同じ request_id・同じ captured_at を送るので、サーバーで二重に記録されない
//   ・ページを読み込み直しても（カメラの画面の自動の読み込み直し・ログインのやり直し）、残っている分から送る
//   ・サーバーが発行した使い捨ての値（challenge）も、ここにためておく（回線が切れても顔認証を続けられるように）
//   IndexedDB が使えないブラウザ（プライベートモードなど）では、ページを開いている間だけメモリにためる

const DB_NAME = 'face-checkin';
const DB_VERSION = 1;
const OUTBOX = 'outbox';         // 送っていない受付（キーは request_id）
const CHALLENGES = 'challenges'; // まだ使っていない使い捨ての値（キーは nonce）

let dbPromise = null;
const memory = { [OUTBOX]: new Map(), [CHALLENGES]: new Map() }; // IndexedDB が使えないとき

function openDb() {
    if (dbPromise) return dbPromise;
    dbPromise = new Promise((resolve) => {
        if (!('indexedDB' in window)) {
            resolve(null);
            return;
        }
        let request;
        try {
            request = indexedDB.open(DB_NAME, DB_VERSION);
        } catch {
            resolve(null);
            return;
        }
        request.onupgradeneeded = () => {
            const db = request.result;
            if (!db.objectStoreNames.contains(OUTBOX)) db.createObjectStore(OUTBOX, { keyPath: 'request_id' });
            if (!db.objectStoreNames.contains(CHALLENGES)) db.createObjectStore(CHALLENGES, { keyPath: 'nonce' });
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => resolve(null); // 使えなければメモリにためる
        request.onblocked = () => resolve(null);
    });
    return dbPromise;
}

// IndexedDB の1回の操作を Promise にする（使えないときはメモリの Map で同じことをする）
async function run(storeName, mode, operate, fallback) {
    const db = await openDb();
    if (!db) return fallback(memory[storeName]);
    return new Promise((resolve, reject) => {
        const tx = db.transaction(storeName, mode);
        const request = operate(tx.objectStore(storeName));
        tx.oncomplete = () => resolve(request?.result);
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error);
    });
}

// =====================================================================
// 送っていない受付
//   { request_id, url, body, created_at, attempts, next_at }
// =====================================================================
export const outbox = {
    put: (item) => run(OUTBOX, 'readwrite', (s) => s.put(item), (m) => { m.set(item.request_id, item); }),
    remove: (requestId) => run(OUTBOX, 'readwrite', (s) => s.delete(requestId), (m) => { m.delete(requestId); }),
    all: () => run(OUTBOX, 'readonly', (s) => s.getAll(), (m) => [...m.values()]),
    count: () => run(OUTBOX, 'readonly', (s) => s.count(), (m) => m.size),
};

// =====================================================================
// 使い捨ての値（{ nonce, action, expires_at }）
// =====================================================================
export const challengeStore = {
    addAll: async (list) => {
        for (const c of list) {
            await run(CHALLENGES, 'readwrite', (s) => s.put(c), (m) => { m.set(c.nonce, c); });
        }
    },
    // 期限の切れていないものを1つ取り出す（取り出したものは消す。期限切れも、ここで消す）
    //   nowMs … サーバーの時計に合わせた今（ミリ秒）
    //   marginMs … 期限までこれ以上残っているものだけ使う（顔を撮り終えるまでの余裕）
    take: async (nowMs, marginMs) => {
        const all = await run(CHALLENGES, 'readonly', (s) => s.getAll(), (m) => [...m.values()]);
        all.sort((a, b) => Date.parse(a.expires_at) - Date.parse(b.expires_at)); // 期限の近いものから使う
        let picked = null;
        for (const c of all) {
            const usable = Date.parse(c.expires_at) - nowMs > marginMs;
            if (usable && picked === null) picked = c;
            if (!usable || c === picked) {
                await run(CHALLENGES, 'readwrite', (s) => s.delete(c.nonce), (m) => { m.delete(c.nonce); });
            }
        }
        return picked;
    },
    // 期限が marginMs 以上残っているものの数
    usableCount: async (nowMs, marginMs) => {
        const all = await run(CHALLENGES, 'readonly', (s) => s.getAll(), (m) => [...m.values()]);
        return all.filter((c) => Date.parse(c.expires_at) - nowMs > marginMs).length;
    },
};