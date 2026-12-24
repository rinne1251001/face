// すべての画面で読み込む（layouts/app.blade.php）
import { pendingCountFor, pendingSummaryFor, deleteCheckinStore } from './checkin-outbox.js';

// 画面の HTML に onsubmit・onclick・onchange を書かない（CSP で、インラインのスクリプトを止められるように。config/security.php）
// 代わりに、次の data 属性を付けると、ここでまとめて動かす

// data-confirm-message="確かめる文"：押す前に確かめる。キャンセルなら送らない
//   フォームに付けたら送る前、ボタンに付けたら押したとき（ほかの送信の処理より先に確かめる）
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const message = form.dataset.confirmMessage;
    if (message !== undefined && !window.confirm(message)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);
document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('button[data-confirm-message], input[data-confirm-message]') : null;
    if (button instanceof HTMLElement && !window.confirm(button.dataset.confirmMessage ?? '')) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);

// data-submit-on-change：選んだらすぐ、そのフォームを送る（絞り込み）
//   値なし … requestSubmit()（ふつうにボタンを押したときと同じ。入力のチェックも動く）
//   "plain" … submit()（年度の切り替え。その画面を、選んだ年度で開き直すだけ）
document.addEventListener('change', (event) => {
    const field = event.target;
    if (!(field instanceof HTMLSelectElement) || field.dataset.submitOnChange === undefined || !field.form) return;
    if (field.dataset.submitOnChange === 'plain') {
        field.form.submit();
    } else {
        field.form.requestSubmit();
    }
});

// 先生の画面の「未送信 n 件」（layouts/app.blade.php の #checkin-pending。受付の画面にはない。受付の画面では face-checkin.js が出す）
//   回線が切れていて端末にたまった受付は、受付の画面を開いている間しか送れない。画面を離れたまま忘れて、その日のうちに
//   送れなくなるのを防ぐために、先生のどの画面でも、件数と、最後に受付をした画面へのリンクを出す
const pendingNotice = document.getElementById('checkin-pending');
if (pendingNotice) {
    const PENDING_CHECK_INTERVAL = 15000; // 件数を数え直す間隔（ミリ秒。別のタブの受付の画面が送り終えたら消す）
    const link = pendingNotice.querySelector('a');
    const showPending = async () => {
        const { count, page } = await pendingSummaryFor(pendingNotice.dataset.owner).catch(() => ({ count: 0, page: null }));
        pendingNotice.querySelector('strong').textContent = `未送信の受付が ${count} 件あります。`;
        // 端末に保存してある値なので、このサイトの先生の画面だけを開く（それ以外・わからないときは、はじめから入っているリンクのまま）
        if (page?.startsWith('/teacher/')) link.href = page;
        pendingNotice.hidden = count === 0;
    };
    showPending();
    setInterval(() => { if (!document.hidden) showPending(); }, PENDING_CHECK_INTERVAL);
    window.addEventListener('pageshow', (event) => { if (event.persisted) showPending(); }); // 「戻る」で前の画面を出したとき
    document.addEventListener('visibilitychange', () => { if (!document.hidden) showPending(); });
}

// 教師のログアウト：この先生の分として端末に保存した受付（未送信の受付・使い捨ての値・記録されなかった受付・鍵）を消してから送る
//   同じパソコンで次にログインした先生に、前の先生の分を使わせない・送らせない（特徴量を端末に残さない）
//   未送信の受付があるときは、消してよいか確かめる（消すと、その受付はもう送れない）
document.querySelectorAll('form[data-checkin-owner]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
        if (form.dataset.cleared === '1') return; // 消し終えて送り直すとき
        event.preventDefault();
        const owner = form.dataset.checkinOwner;
        const pending = await pendingCountFor(owner).catch(() => 0);
        if (pending > 0 && !window.confirm(`未送信の受付が ${pending} 件あります。ログアウトすると送れなくなります。ログアウトしますか？`)) {
            return;
        }
        await deleteCheckinStore(owner).catch(() => { });
        form.dataset.cleared = '1';
        form.submit();
    });
});