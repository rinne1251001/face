// 出席URLの画面から、サーバーに送る（remote-checkin.js が使う）
//
// 学校の中では、みんなが同じ接続元（IP）から送るので、だれかが送り続けると、サーバーは処理できる量までに抑えて、残りを断る
// （429・503。docs/operations.md の「出席URLとログイン画面の、送り過ぎを止める」）
// 断る分は、どの送信かを選んでいない。少しずつ間をあけて送り直せば、そのうち必ず通るので、画面はそのままで、自動で送り直す
//   ・送り直しの間隔は、ばらばらにする（同時に断られた生徒が、また同時に送らないように）
//   ・顔認証は request_id が同じなので、送り直しても二重に記録されない
//   ・サーバーが「長く待つように」と言ってきたとき（この画面の回数制限。Retry-After が長い）は、送り直さずに知らせる
//
// 整理券（この画面を開いたときにもらうクッキー。App\Services\Checkin\RemoteTicket）が切れていたら、もらい直して、もう一度だけ送る

const REQUEST_TIMEOUT = 15000; // サーバーの返事を待つ時間（ミリ秒。自宅の回線でも待てるように、教室より長め）
const BUSY_LIMIT = 60000;      // 混み合っているとき、送り直しを続ける時間（ミリ秒）
const BUSY_WAIT = 1000;        // 送り直すまでの時間（これに 0〜1 秒を足す）
const BUSY_RETRY_AFTER = 5;    // Retry-After（秒）がこれより長ければ、混み合っているのではなく、この画面の回数制限

const pause = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

const isBusy = (res) => (res.status === 429 || res.status === 503) && Number(res.headers.get('Retry-After') ?? 0) <= BUSY_RETRY_AFTER;

// 1回送る。返事がなければ、network が true の Error にする
async function request(url, options) {
    try {
        return await fetch(url, { ...options, signal: AbortSignal.timeout(REQUEST_TIMEOUT) });
    } catch (e) {
        const error = new Error(e.name === 'TimeoutError'
            ? 'サーバーの返事がありませんでした。通信を確かめて、もう一度お願いします。'
            : 'サーバーにつながりませんでした。通信を確かめて、もう一度お願いします。', { cause: e });
        error.network = true;
        throw error;
    }
}

// 混み合っている間は、送り直す（BUSY_LIMIT まで。過ぎたら、最後の返事をそのまま返す）
async function requestUntilAccepted(url, options, onBusy) {
    const until = Date.now() + BUSY_LIMIT;
    for (; ;) {
        const res = await request(url, options);
        if (!isBusy(res) || Date.now() >= until) return res;
        onBusy();
        await pause(BUSY_WAIT + Math.random() * 1000);
    }
}

// 送る。返事の JSON（result・message）を返す。HTTP のエラーは、画面に出せる文の Error にする
//   422（入力のチェック）のときは、項目ごとの文を error.fields に入れる
//   200 でも、中身を読めない・result がない（本文の途中で回線が切れた・フィルターやプロキシが返した画面 など）ときは、
//   返事がなかったのと同じ通信エラーにする（顔認証は sendCheckin() が、同じ request_id で送り直す）
//   onBusy … 混み合って送り直すたびに呼ぶ（案内を出すため）
export async function send(url, body, { onBusy = () => { } } = {}) {
    const options = {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body),
    };
    let res = await requestUntilAccepted(url, options, onBusy);
    let data = await res.json().catch(() => null) ?? {};
    if (res.status === 403 && data.result === 'ticket') {
        // 整理券をもらい直す（画面を開くのと同じ。返事のクッキーだけを使う）
        await requestUntilAccepted(location.href, { headers: { Accept: 'text/html' } }, onBusy);
        res = await requestUntilAccepted(url, options, onBusy);
        data = await res.json().catch(() => null) ?? {};
    }

    if (res.ok) {
        if (typeof data.result === 'string') return data;
        const error = new Error('サーバーの返事を読み取れませんでした。通信を確かめて、もう一度お願いします。');
        error.network = true;
        throw error;
    }

    const messages = {
        403: '画面を開いてから時間がたちました。ページを再読み込みしてください。',
        429: '混み合っています。少し待ってから、もう一度お願いします。',
    };
    const error = new Error(messages[res.status] ?? data.message ?? `通信エラー（${res.status}）`);
    error.status = res.status;
    error.fields = res.status === 422 ? (data.errors ?? {}) : {};
    throw error;
}
