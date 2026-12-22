{{-- 出席URLのコピー（partials.copy-button のボタン）。画面に1回だけ入れる（@push('scripts') の中で @include する）
     クリップボードの API が使えないとき（http の別のパソコンから開いた など）は、選んだ文字をコピーする古いやり方にする
     コピーできたら、2秒だけアイコンを ✓ にして、読み上げにも「コピーしました」と知らせる --}}
<p class="sr-only" id="copyStatus" aria-live="polite"></p>
<script nonce="{{ Vite::cspNonce() }}">
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy]');
        if (!button) return;

        const text = button.dataset.copy;
        let copied = false;
        try {
            await navigator.clipboard.writeText(text);
            copied = true;
        } catch {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.append(area);
            area.select();
            copied = document.execCommand('copy');
            area.remove();
        }

        const icon = button.querySelector('.material-symbols-outlined');
        document.getElementById('copyStatus').textContent = copied ? 'URLをコピーしました' : 'コピーできませんでした。URLを選んでコピーしてください';
        if (!copied || !icon) return;
        icon.textContent = 'check';
        button.classList.add('is-copied');
        setTimeout(() => {
            icon.textContent = 'content_copy';
            button.classList.remove('is-copied');
        }, 2000);
    });
</script>