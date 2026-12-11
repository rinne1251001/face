// すべての画面で読み込む（layouts/app.blade.php）
import { pendingCountFor, deleteCheckinStore } from './checkin-outbox.js';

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