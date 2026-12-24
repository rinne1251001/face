// 出席受付の送信（face-checkin.js）：送る・送り直す・端末にためておいた分をあとから送る
//   ためておく場所は checkin-outbox.js。画面の部品（DOM）は、ここでは触らない（知らせることは、コンストラクタで受け取る関数を呼ぶ）
//   考え方は face-checkin.js の「回線が不安定なとき」を参照。動きは tests/js/checkin-queue.test.js で確かめている（npm test）
import { dayOf, outbox, failed } from './checkin-outbox.js';

export const REQUEST_TIMEOUT = 8000; // サーバーの返事を待つ時間（ミリ秒）。これを過ぎたら打ち切る

// 送り直し（間隔を延ばしながら：RETRY_BASE → ×2 → … → RETRY_MAX。少しずらして、カメラがいっせいに送らないようにする）
const INLINE_ATTEMPTS = 2;      // 受付の場で待って送る回数（これでだめなら端末に保存して、あとで送る）
const RETRY_BASE = 1000;        // 最初の送り直しまでの時間（ミリ秒）
const RETRY_MAX_INLINE = 2000;  // 受付の場での送り直しは、この時間（ミリ秒）より長く待たない
const INLINE_WINDOW = INLINE_ATTEMPTS * (REQUEST_TIMEOUT + RETRY_MAX_INLINE); // 受付の場で送っている時間の上限（ミリ秒）
const RETRY_MAX = 60000;        // 送り直しの間隔の上限（ミリ秒）
const FLUSH_INTERVAL = 5000;    // 端末に保存した送信を、送れるか調べる間隔（ミリ秒）
// 端末に保存した送信は、その日のうちだけ送る（サーバーも同じ日の分だけ受け付ける。日付が変わったら「記録されなかった受付」にする）
const FAILED_KEEP = 3 * 24 * 3600 * 1000; // 「記録されなかった受付」を残しておく時間（ミリ秒。先生が一覧を消さなくても、これで消える）
const RETRY_STATUSES = [408, 425, 429, 500, 502, 503, 504]; // 返事があっても送り直す HTTP ステータス
// 端末に保存した送信が、サーバーのエラー（500 など）になったとき（flush()）
const SERVER_ERROR_LIMIT = 8;  // この回数エラーになっても、サーバーが動いているなら「記録されなかった受付」にする（間隔を延ばしながらなので、およそ5分）
const SERVER_ERROR_STREAK = 3; // 続けて、この件数がエラーになったら、サーバー全体の問題とみなして、しばらく止める
const DELIVERED = ['recorded', 'already']; // あとから送れた受付のうち、出席の記録になったもの（これ以外は「記録されなかった受付」に残す）

const sleep = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

// 送り直せば届くかもしれない失敗か（返事がなかった・408・429・5xx）
export const retriable = (e) => !e.status || RETRY_STATUSES.includes(e.status) || e.status >= 500;
// ログインのやり直しが必要な失敗（401：ログインしていない／419：ページを開いてから時間がたちすぎた）
export const needsLogin = (e) => e.status === 401 || e.status === 419;

// 端末に保存した受付を、全部止めるエラーか（返事がない・読めない・混み合っている）。ほかのサーバーのエラーは、その受付だけを後にまわす
const stopsAll = (e) => !e.status || e.status === 429 || e.status === 503;

// 送り直すまでの時間（attempt 回目。間隔を延ばし、少しずらす）
const backoff = (attempt) => {
    const base = Math.min(RETRY_MAX, RETRY_BASE * 2 ** attempt);
    return Math.round(base * (0.8 + Math.random() * 0.4));
};

// 次に送るまでの時間（間隔を延ばした時間と、サーバーの Retry-After の長いほう）
const retryDelay = (attempt, error) => Math.max(backoff(attempt), error?.retryAfterMs ?? 0);

// 返事の Retry-After（秒数か日時）を、ミリ秒にする（なければ null）
function retryAfterMs(res) {
    const value = res.headers.get('Retry-After');
    if (!value) return null;
    const seconds = Number(value);
    if (Number.isFinite(seconds)) return Math.max(0, seconds * 1000);
    const at = Date.parse(value);
    return Number.isNaN(at) ? null : Math.max(0, at - Date.now());
}

// 送って、返事の JSON を返す（200 なのに読めなければ null）
async function request(url, body) {
    let res;
    try {
        res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify(body),
            signal: AbortSignal.timeout(REQUEST_TIMEOUT),
        });
    } catch (e) {
        throw new Error(
            e.name === 'TimeoutError' ? 'サーバーの返事がありませんでした（時間切れ）。' : 'サーバーにつながりませんでした。',
            { cause: e },
        );
    }
    // ログインの画面に移された（「ログインできない」設定になった など）→ ログイン切れと同じに扱う
    if (res.redirected) {
        const error = new Error('ログインが切れました。');
        error.status = 401;
        throw error;
    }
    const json = await res.json().catch(() => null);
    const data = json !== null && typeof json === 'object' ? json : null;
    if (!res.ok) {
        const error = new Error(data?.message ?? `通信エラー（${res.status}）`);
        error.status = res.status;
        error.retryAfterMs = retryAfterMs(res);
        throw error;
    }
    return data;
}

// サーバーが動いているか（この画面をもう一度開けるか。ログインの確認と画面の用意で、データベースも使う）
async function serverIsUp() {
    try {
        const res = await fetch(location.href, { method: 'HEAD', cache: 'no-store', signal: AbortSignal.timeout(REQUEST_TIMEOUT) });
        return res.ok && !res.redirected;
    } catch {
        return false;
    }
}

export class CheckinQueue {
    pendingCount = 0;     // 未送信の件数（画面を離れるときに、すぐに調べられるように覚えておく）
    loginExpired = false; // ログインが切れた（この画面を開いたままにしても、もう送れない）

    #serverNowMs;
    #onStatus;
    #onCounts;
    #onDelayed;
    #lastReplies = [];     // 最近の送信の結果（noteReply()）
    #flushing = false;
    #flushTimer = null;
    #flushPausedUntil = 0; // 全体を止めている間（この時刻まで、端末に保存した受付を送らない）

    // serverNowMs … サーバーの時計に合わせた今（ミリ秒）を返す関数
    // onStatus    … 状態の行に出す文字が変わった（受付の場で送り直しているとき）
    // onCounts    … 件数を数え直した（pending：未送信、failed：記録されなかった受付）
    // onDelayed   … 端末に保存していた受付が、あとから送れた（サーバーの返事）・送るのをあきらめた（{ result: 'error', message }）
    constructor({ serverNowMs, onStatus, onCounts, onDelayed }) {
        this.#serverNowMs = serverNowMs;
        this.#onStatus = onStatus;
        this.#onCounts = onCounts;
        this.#onDelayed = onDelayed;
    }

    // サーバーに送る（ログイン切れを見分けられるように、HTTPステータスもエラーに付ける）
    //   REQUEST_TIMEOUT を過ぎても返事がなければ打ち切る
    //   返事がなかった（通信が切れた・時間切れ）ときのエラーには status を付けない
    //   200 でも、中身を読めない（JSON でない・途中で切れた）ときは、返事がなかったのと同じエラーにする
    //     成功とみなすと、記録されたかわからないまま、端末に保存した受付を消してしまう
    //     サーバーが受け取っていても、同じ request_id で送り直すので、二重には記録されない
    //   エラーの返事に Retry-After があれば、エラーの retryAfterMs に入れる（送り直すまでの最短の時間）
    //   needsResult … 受付の返事（result が必ず入る）か。入っていなければ、このアプリの返事ではない（プロキシの返した JSON など）
    async post(url, body, { needsResult = false } = {}) {
        const id = body.request_id ?? url; // どの送信か（noteReply()）
        try {
            const data = await request(url, body);
            if (data === null || (needsResult && typeof data.result !== 'string')) {
                throw new Error('サーバーの返事を読み取れませんでした。');
            }
            this.noteReply(id, true);
            return data;
        } catch (e) {
            if (retriable(e) && e.status !== 429) this.noteReply(id, false); // 429 は、回数の制限（サーバーは動いている）
            throw e;
        }
    }

    // 送信の結果を覚えておく（新しい順。送信ごとに1つ、2つまで。ほかの通信＝授業の問い合わせの結果も、画面から入れる）
    //   ある受付がエラーになったとき、サーバー全体の問題か、その受付だけの問題かを見分けるのに使う
    noteReply(id, ok) {
        this.#lastReplies = [{ id, ok }, ...this.#lastReplies.filter((r) => r.id !== id)].slice(0, 2);
    }

    // この受付のほかの、いちばん新しい送信も失敗しているか（サーバー全体の問題かもしれない。ほかに何も送っていなければ false）
    #othersFail(id) {
        return this.#lastReplies.find((r) => r.id !== id)?.ok === false;
    }

    // 受付を送る
    //   request_id … この受付1回分のキー。送り直しでも同じ値（と同じ captured_at）を送るので、
    //                最初の送信がサーバーに届いていても二重に記録されず、返事も「記録しました」になる
    //   queue が true（出席を記録する送信）なら、送る前に端末に保存し、INLINE_ATTEMPTS 回でだめなら
    //   保存したままにして { result: 'queued' } を返す（あとで flush() が送る）
    //   queue が false（入校証の持ち主を調べるだけ）なら、保存はせず、だめならエラーにする
    async postWithRetry(url, body, { queue = false } = {}) {
        // 受付の場で送っている間は、flush() が同じ受付を送らないように、次の時刻を先にしておく
        //   day … かざした・写した日（サーバーのタイムゾーン）。この日のうちに送れなければ「記録されなかった受付」にする
        const item = {
            request_id: crypto.randomUUID(),
            url,
            body,
            created_at: Date.now(),
            lead: Math.max(0, this.#serverNowMs() - this.#capturedMs(body)), // かざしてから、ここまでにかかった時間（顔を撮る時間など。#sentAtOf() で使う）
            day: dayOf(this.#capturedMs(body)),
            attempts: 0,
            next_at: Date.now() + INLINE_WINDOW,
            page: location.pathname + location.search, // この受付をした画面（ほかの画面に出す「未送信 n 件」のリンク。app.js）
        };
        if (queue) await this.#saveItem(item);

        let lastError = null;
        for (let attempt = 0; attempt < INLINE_ATTEMPTS; attempt++) {
            try {
                const r = await this.post(url, this.#payloadOf(item), { needsResult: true });
                if (queue) await this.#removeItem(item.request_id);
                return r;
            } catch (e) {
                lastError = e;
                if (!retriable(e)) {
                    // ログインのやり直しが必要なときは、保存したまま（ログインし直したあとで送る）
                    if (queue && !needsLogin(e)) await this.#removeItem(item.request_id);
                    throw e;
                }
                // サーバーが Retry-After で、受付の場で待てるより長く待つように言ってきたら、ここでは送り直さない
                if ((e.retryAfterMs ?? 0) > RETRY_MAX_INLINE) break;
                if (attempt < INLINE_ATTEMPTS - 1) {
                    this.#onStatus('通信が不安定です。もう一度送っています…');
                    await sleep(Math.min(RETRY_MAX_INLINE, retryDelay(attempt, e)));
                }
            }
        }

        if (!queue) throw lastError;

        item.attempts = INLINE_ATTEMPTS;
        item.next_at = Date.now() + retryDelay(INLINE_ATTEMPTS, lastError);
        await this.#saveItem(item);
        this.#scheduleFlush();
        return {
            result: 'queued',
            message: '通信が不安定なため、この受付を端末に保存しました。つながったら自動で送ります。',
        };
    }

    // 件数を数え直して、画面に知らせる
    async updateCounts() {
        this.pendingCount = await outbox.count().catch(() => 0);
        this.#onCounts({ pending: this.pendingCount, failed: await failed.count().catch(() => 0) });
    }

    // 端末に保存した受付を、古い順に送る（送れたものから消す）
    //   まだつながらない（返事がない・読めない）・混み合っている（429・503）ときは、全体を止めて、ほかの分も次の機会にまわす
    //   それ以外のサーバーのエラー（500 など）は、その受付だけの問題かもしれないので、後にまわして、次の1件へ進む
    //     1件が送れないだけで、後ろの受付が全部止まって、その日のうちに送れなくなるのを防ぐ
    //     先にかざした分があとから届いて、出席・遅刻が食い違うときは、サーバーが「要確認」を付ける（RecordAttendance）
    //     ・続けて SERVER_ERROR_STREAK 件がエラーになったら、サーバー全体の問題とみなして、全体を止める
    //     ・その受付だけが SERVER_ERROR_LIMIT 回エラーになったら「記録されなかった受付」にする
    //       データベースが止まっているときのように、ほかの送信もエラーになっている間は数えない。あきらめる前にも、サーバーが
    //       動いているか確かめる（serverIsUp()）。サーバーが直れば送れる受付を、あきらめてしまわないように
    //   ログインのやり直しが必要なときは、保存したままやめる（ページを読み込み直してから送る）
    //   出席の記録にならなかった返事（recorded・already 以外）と、送り直しても届かないエラーは「記録されなかった受付」に残す
    //   かざした・写した日のうちに送れなかった分も「記録されなかった受付」にする（サーバーは同じ日の分だけ受け付ける）
    //   終わったら、FLUSH_INTERVAL 後にもう一度調べる（はじめの1回は、画面を開いたときに呼ぶ）
    async flush() {
        if (this.#flushing) return;
        this.#flushing = true;
        try {
            const today = dayOf(this.#serverNowMs());
            await failed.prune(Date.now(), FAILED_KEEP);
            const items = (await outbox.all()).sort((a, b) => a.created_at - b.created_at);
            for (const item of items.filter((i) => i.day !== today)) {
                await this.#keepFailed(item, 'expired', '');
                await outbox.remove(item.request_id);
            }
            if (Date.now() < this.#flushPausedUntil) return;

            // いま送ってよいものだけ（後にまわした受付と、受付の場で送っている途中の受付は飛ばす）
            const startedAt = Date.now();
            let streak = 0; // 続けてサーバーのエラーになった件数
            for (const item of items.filter((i) => i.day === today && i.next_at <= startedAt)) {
                try {
                    const r = await this.post(item.url, this.#payloadOf(item), { needsResult: true });
                    streak = 0;
                    if (!DELIVERED.includes(r.result)) await this.#keepFailed(item, r.result, r.message);
                    await outbox.remove(item.request_id);
                    this.#onDelayed(r);
                } catch (e) {
                    if (needsLogin(e)) {
                        this.loginExpired = true;
                        break;
                    }
                    if (!retriable(e)) {
                        streak = 0;
                        await this.#giveUp(item, e.message);
                        continue;
                    }
                    item.attempts += 1;
                    item.next_at = Date.now() + retryDelay(item.attempts, e);
                    if (stopsAll(e)) {
                        this.#flushPausedUntil = item.next_at;
                        await outbox.put(item);
                        break;
                    }

                    // その受付だけのエラーかもしれない：後にまわして、次の1件へ進む
                    streak += 1;
                    if (!this.#othersFail(item.request_id)) {
                        item.server_errors = (item.server_errors ?? 0) + 1;
                        if (item.server_errors >= SERVER_ERROR_LIMIT && await serverIsUp()) {
                            await this.#giveUp(item, `サーバーのエラーが続いたため、送れませんでした（${e.message}）。`);
                            continue;
                        }
                    }
                    await outbox.put(item);
                    if (streak >= SERVER_ERROR_STREAK) {
                        this.#flushPausedUntil = item.next_at;
                        break;
                    }
                }
            }
        } catch (e) {
            console.warn(e);
        } finally {
            this.#flushing = false;
            this.updateCounts();
            this.#scheduleFlush();
        }
    }

    #scheduleFlush() {
        clearTimeout(this.#flushTimer);
        this.#flushTimer = setTimeout(() => this.flush(), FLUSH_INTERVAL);
    }

    // 送る中身の、かざした・写した時刻（ミリ秒。なければ今）
    #capturedMs(body) {
        const ms = Date.parse(body.captured_at ?? '');
        return Number.isNaN(ms) ? this.#serverNowMs() : ms;
    }

    // 送る中身（送るたびに、いまの送った時刻を付ける）
    #payloadOf(item) {
        return { ...item.body, request_id: item.request_id, sent_at: this.#sentAtOf(item) };
    }

    // 送った時刻を、captured_at と同じ時計で表したもの
    //   captured_at に、かざしてから送るまでにたった時間（端末の時計どうしの差）を足す
    //   いまのサーバーの時刻（serverNowMs()）は使わない：保存したあとで時計のずれを測り直していると、
    //   captured_at と違う時計になり、たまっていた時間が正しく出ない
    #sentAtOf(item) {
        return new Date(this.#capturedMs(item.body) + (item.lead ?? 0) + Math.max(0, Date.now() - item.created_at)).toISOString();
    }

    async #saveItem(item) {
        try {
            await outbox.put(item);
        } catch (e) {
            console.warn('端末に保存できませんでした', e);
        }
        this.updateCounts();
    }

    async #removeItem(requestId) {
        try {
            await outbox.remove(requestId);
        } catch (e) {
            console.warn(e);
        }
        this.updateCounts();
    }

    // 記録されなかった受付として残す（特徴量・入校証の IDm は残さない。どの受付か・いつか・なぜか だけ）
    async #keepFailed(item, result, message) {
        try {
            await failed.put({
                request_id: item.request_id,
                day: item.day,
                kind: item.body.embedding ? 'face' : 'card',
                captured_at: item.body.captured_at ?? null,
                result,
                message: message ?? '',
                failed_at: Date.now(),
            });
        } catch (e) {
            console.warn('記録されなかった受付を残せませんでした', e);
        }
    }

    // 送るのをあきらめて「記録されなかった受付」に残す
    async #giveUp(item, message) {
        await this.#keepFailed(item, 'error', message);
        await outbox.remove(item.request_id);
        this.#onDelayed({ result: 'error', message });
    }
}
