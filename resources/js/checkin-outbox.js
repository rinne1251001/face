// 出席受付の送信を、端末（IndexedDB）にためておく
//   回線が切れても、受付の送信（request_id・captured_at・送る中身）を消さずに残し、つながったら送り直す
//   ・送り直しても同じ request_id・同じ captured_at を送るので、サーバーで二重に記録されない
//   ・ページを読み込み直しても（カメラの画面の自動の読み込み直し・ログインのやり直し）、残っている分から送る
//   ・サーバーが発行した使い捨ての値（challenge）も、ここにためておく（回線が切れても顔認証を続けられるように）
//   ・送れたが記録にならなかった受付・断られた受付は「記録されなかった受付」として残す（特徴量は残さない）
//
// だれの分か（owner）ごとに、別のデータベースにする（configure() で決める。例：face-checkin:teacher:5）
//   同じパソコンで次の時限の先生がログインしても、前の先生の使い捨ての値や未送信の受付を使わない・送らない。
//   ログアウトのときは deleteCheckinStore() で消す（app.js と face-checkin.js）
//
// 送る中身（特徴量＝生体情報・入校証の IDm）は、取り出せない鍵（WebCrypto の AES-GCM。extractable: false）で暗号化して保存する
//   鍵もこのデータベースに置くが、JavaScript からも鍵の中身は読み出せない（開発者ツールや、ファイルをのぞいても平文では見えない）。
//   ブラウザのプロフィールごと持ち出されたときまでは守れないので、残す期間も短くする（その日のうちだけ。サーバーも同じ日の分しか受け付けない）
//   暗号化できないブラウザ（https でないページなど）では、端末に保存せず、ページを開いている間だけメモリにためる
//   IndexedDB が使えないブラウザ（プライベートモードなど）でも、メモリにためる

const DB_PREFIX = 'face-checkin';
const LEGACY_DB_NAME = 'face-checkin'; // 前の版（だれの分か分けていなかったころ）のデータベース。見つけたら消す
const DB_VERSION = 1;
const OUTBOX = 'outbox';         // 送っていない受付（キーは request_id。中身は暗号化）
const CHALLENGES = 'challenges'; // まだ使っていない使い捨ての値（キーは nonce）
const FAILED = 'failed';         // 記録されなかった受付（キーは request_id。中身は暗号化。特徴量は入れない）
const KEYS = 'keys';             // 暗号化の鍵（取り出せない CryptoKey）と、返事を待っている補充のキー（batch_id）
const SEALED_STORES = [OUTBOX, FAILED];
const KEY_ID = 'outbox';
const BATCH_KEY_ID = 'challenge-batch';
const DELETE_TIMEOUT = 1500;     // データベースを消すのを待つ時間（ミリ秒。ほかのタブが開いていると、消えるまで待たされる）

let dbName = null;
let timeZone = undefined;
let dbPromise = null;
let keyPromise = null;
const memory = { [OUTBOX]: new Map(), [CHALLENGES]: new Map(), [FAILED]: new Map(), [KEYS]: new Map() }; // 保存できないとき

// だれの分かを決める（いちばん最初に1回だけ呼ぶ）
//   owner    … 'teacher:5' ／ 'camera:3' など（画面の data-owner）
//   timeZone … 「その日」を決めるタイムゾーン（画面の data-timezone。サーバーの app.timezone）
export function configure(options) {
    if (dbName !== null) return;
    dbName = databaseName(options.owner);
    timeZone = options.timeZone || undefined;
    deleteDatabase(LEGACY_DB_NAME); // 前の版のデータベース（平文の特徴量が残っているかもしれない）
}

const databaseName = (owner) => `${DB_PREFIX}:${owner || 'unknown'}`;

// その日（'YYYY-MM-DD'。サーバーのタイムゾーンで数える）
export function dayOf(ms) {
    return new Date(ms).toLocaleDateString('sv-SE', { timeZone });
}

function openDb(name = dbName) {
    const open = () => new Promise((resolve) => {
        if (!('indexedDB' in window) || name === null) {
            resolve(null);
            return;
        }
        let request;
        try {
            request = indexedDB.open(name, DB_VERSION);
        } catch {
            resolve(null);
            return;
        }
        request.onupgradeneeded = () => {
            const db = request.result;
            for (const [store, keyPath] of [[OUTBOX, 'request_id'], [CHALLENGES, 'nonce'], [FAILED, 'request_id'], [KEYS, 'id']]) {
                if (!db.objectStoreNames.contains(store)) db.createObjectStore(store, { keyPath });
            }
        };
        request.onsuccess = () => {
            const db = request.result;
            db.onversionchange = () => db.close(); // 消すとき（ログアウト）に、開いたままで邪魔をしない
            resolve(db);
        };
        request.onerror = () => resolve(null); // 使えなければメモリにためる
        request.onblocked = () => resolve(null);
    });
    if (name !== dbName) return open();
    dbPromise ??= open();
    return dbPromise;
}

// 暗号化の鍵（はじめてなら作って保存する）。暗号化できないブラウザでは null
function getKey() {
    keyPromise ??= (async () => {
        const db = await openDb();
        if (!db || !globalThis.crypto?.subtle) return null;
        try {
            const saved = await rawRun(db, KEYS, 'readonly', (s) => s.get(KEY_ID));
            if (saved?.key) return saved.key;
            const key = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
            await rawRun(db, KEYS, 'readwrite', (s) => s.put({ id: KEY_ID, key }));
            return key;
        } catch (e) {
            console.warn('暗号化の鍵を用意できませんでした', e);
            return null;
        }
    })();
    return keyPromise;
}

function rawRun(db, storeName, mode, operate) {
    return new Promise((resolve, reject) => {
        const tx = db.transaction(storeName, mode);
        const request = operate(tx.objectStore(storeName));
        tx.oncomplete = () => resolve(request?.result);
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error);
    });
}

// IndexedDB の1回の操作を Promise にする（使えないとき・暗号化できないときは、メモリの Map で同じことをする）
async function run(storeName, mode, operate, fallback) {
    const db = await openDb();
    const persistent = db && (!SEALED_STORES.includes(storeName) || await getKey());
    if (!persistent) return fallback(memory[storeName]);
    return rawRun(db, storeName, mode, operate);
}

async function seal(value) {
    const key = await getKey();
    if (!key) return { plain: value }; // メモリにだけ置くとき
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const data = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode(JSON.stringify(value)));
    return { iv, data };
}

async function unseal(sealed) {
    if (sealed?.plain) return sealed.plain;
    const key = await getKey();
    if (!key || !sealed?.iv || !sealed?.data) return null;
    try {
        const plain = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: sealed.iv }, key, sealed.data);
        return JSON.parse(new TextDecoder().decode(plain));
    } catch {
        return null; // 鍵が作り直された（ブラウザのデータを一部消した）など。読めない分は捨てる
    }
}

// =====================================================================
// 送っていない受付
//   使う側の形：{ request_id, url, body, created_at, day, attempts, next_at, server_errors, page }
//   保存する形：{ request_id, created_at, day, attempts, next_at, server_errors, page, sealed }（url・body は暗号化して sealed に入れる）
//     page … 受付をした画面のパス（どの授業の何限か。ほかの画面からのリンクに使う。だれの受付かはわからない）
// =====================================================================
export const outbox = {
    put: async (item) => {
        const { url, body, ...meta } = item;
        const row = { ...meta, sealed: await seal({ url, body }) };
        return run(OUTBOX, 'readwrite', (s) => s.put(row), (m) => { m.set(item.request_id, row); });
    },
    remove: (requestId) => run(OUTBOX, 'readwrite', (s) => s.delete(requestId), (m) => { m.delete(requestId); }),
    // 読めない（復号できない）ものは消して、読めたものだけを返す
    all: async () => {
        const rows = await run(OUTBOX, 'readonly', (s) => s.getAll(), (m) => [...m.values()]);
        const items = [];
        for (const { sealed, ...meta } of rows) {
            const opened = await unseal(sealed);
            if (opened === null) {
                await outbox.remove(meta.request_id);
                continue;
            }
            items.push({ ...meta, ...opened });
        }
        return items;
    },
    count: () => run(OUTBOX, 'readonly', (s) => s.count(), (m) => m.size),
};

// =====================================================================
// 記録されなかった受付（送れたが記録にならなかった・断られた・送れないまま日付が変わった）
//   { request_id, day, kind（'card' | 'face'）, captured_at, result, message, failed_at }
//   特徴量・入校証の IDm は入れない。消すのは、先生が「一覧を消す」を押したときと、keepDays 日たったとき
// =====================================================================
export const failed = {
    put: async (entry) => {
        const { request_id: requestId, failed_at: failedAt } = entry;
        const row = { request_id: requestId, failed_at: failedAt, sealed: await seal(entry) };
        return run(FAILED, 'readwrite', (s) => s.put(row), (m) => { m.set(requestId, row); });
    },
    all: async () => {
        const rows = await run(FAILED, 'readonly', (s) => s.getAll(), (m) => [...m.values()]);
        const entries = [];
        for (const row of rows) {
            const opened = await unseal(row.sealed);
            if (opened !== null) entries.push(opened);
        }
        return entries.sort((a, b) => b.failed_at - a.failed_at); // 新しいものから
    },
    count: () => run(FAILED, 'readonly', (s) => s.count(), (m) => m.size),
    clear: () => run(FAILED, 'readwrite', (s) => s.clear(), (m) => { m.clear(); }),
    // keepMs より前に残したものを消す
    prune: async (nowMs, keepMs) => {
        const rows = await run(FAILED, 'readonly', (s) => s.getAll(), (m) => [...m.values()]);
        for (const row of rows) {
            if (nowMs - row.failed_at > keepMs) {
                await run(FAILED, 'readwrite', (s) => s.delete(row.request_id), (m) => { m.delete(row.request_id); });
            }
        }
    },
};

// =====================================================================
// 使い捨ての値（{ nonce, action, expires_at }）。だれの分かごとのデータベースなので、ほかの人の値は使わない
//   補充のキー（batch_id）… 返事が届くまで、同じキーで送り直す。サーバーは同じキーなら同じ値を返すので、
//     返事だけが回線で失われても、だれも持っていない値がサーバーの枠（max_unused）を占めない
//     ページを読み込み直しても続きから送れるように、値と同じデータベースに置く
// =====================================================================
export const challengeStore = {
    // 返事を待っている補充のキー（なければ作って保存する）
    pendingBatch: async () => {
        const saved = await run(KEYS, 'readonly', (s) => s.get(BATCH_KEY_ID), (m) => m.get(BATCH_KEY_ID));
        if (saved?.batch_id) return saved.batch_id;
        const row = { id: BATCH_KEY_ID, batch_id: crypto.randomUUID() };
        await run(KEYS, 'readwrite', (s) => s.put(row), (m) => { m.set(BATCH_KEY_ID, row); });
        return row.batch_id;
    },
    // 届いた値をためて、補充のキーを消す（次の補充は新しいキーになる）
    //   1つのトランザクションでする：値だけがたまってキーが残ると、次の補充で同じ値がまた返ってきて、同じ値を2回使ってしまう
    receive: async (list) => {
        const db = await openDb();
        if (!db) {
            for (const c of list) memory[CHALLENGES].set(c.nonce, c);
            memory[KEYS].delete(BATCH_KEY_ID);
            return;
        }
        await new Promise((resolve, reject) => {
            const tx = db.transaction([CHALLENGES, KEYS], 'readwrite');
            for (const c of list) tx.objectStore(CHALLENGES).put(c);
            tx.objectStore(KEYS).delete(BATCH_KEY_ID);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
            tx.onabort = () => reject(tx.error);
        });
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

// =====================================================================
// 受付の画面の外から見る・消す（app.js の「未送信 n 件」と教師の画面のログアウト、face-checkin.js のカメラの画面のログアウト）
// =====================================================================

// その人の未送信の受付の数（データベースがなければ 0）
export async function pendingCountFor(owner) {
    return (await pendingRowsOf(owner)).length;
}

// その人の未送信の受付の数と、最後に受付をした画面のパス（わからなければ null）。ほかの画面に出す「未送信 n 件」（app.js）
//   別のタブの受付の画面が、いま送っている途中のもの（まだ1回も失敗していない）は数えない
export async function pendingSummaryFor(owner) {
    const rows = (await pendingRowsOf(owner)).filter((row) => row.attempts > 0 || row.next_at <= Date.now());
    const newest = rows.sort((a, b) => b.created_at - a.created_at).find((row) => typeof row.page === 'string');
    return { count: rows.length, page: newest?.page ?? null };
}

// その人の未送信の受付（暗号化した中身は、復号しない）
async function pendingRowsOf(owner) {
    const name = databaseName(owner);
    if (!('indexedDB' in window)) return [];
    if (typeof indexedDB.databases === 'function') {
        try {
            const list = await indexedDB.databases();
            if (!list.some((db) => db.name === name)) return []; // ないときに、空のデータベースを作らない
        } catch {
            // 一覧を取れないブラウザでは、開いて数える
        }
    }
    const db = await openDb(name);
    if (!db) return [];
    try {
        return await rawRun(db, OUTBOX, 'readonly', (s) => s.getAll());
    } catch {
        return [];
    } finally {
        if (name !== dbName) db.close();
    }
}

// その人のデータベース（未送信の受付・使い捨ての値・記録されなかった受付・鍵）を消す
export function deleteCheckinStore(owner) {
    const name = databaseName(owner);
    if (name === dbName) {
        // このページで開いているなら、閉じてから消す（次に使うときは、メモリにためる）
        dbPromise?.then((db) => db?.close());
        dbPromise = Promise.resolve(null);
        keyPromise = Promise.resolve(null);
    }
    return deleteDatabase(name);
}

function deleteDatabase(name) {
    return new Promise((resolve) => {
        if (!('indexedDB' in window)) {
            resolve();
            return;
        }
        const timer = setTimeout(resolve, DELETE_TIMEOUT); // ほかのタブが開いたままでも、待ちすぎない
        try {
            const request = indexedDB.deleteDatabase(name);
            request.onsuccess = request.onerror = request.onblocked = () => {
                clearTimeout(timer);
                resolve();
            };
        } catch {
            clearTimeout(timer);
            resolve();
        }
    });
}