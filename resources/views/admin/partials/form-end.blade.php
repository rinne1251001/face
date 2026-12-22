{{-- 項目の多いフォームの、いちばん最後（</form> の直前）に置く
     PHP は、1回の送信で max_input_vars 個（既定 1000）までしか項目を受け取らず、うしろを黙って捨てる。保存できたように見えて、うしろの行がなくなるので、
       1. 大きな表は、送るときに、下の JS が1つの項目（large_tables。JSON）にまとめる。サーバーが、もとの項目に戻す（App\Http\Middleware\UnpackLargeTables）
       2. 最後に form_end=1 を送る。届かなければ、途中で切れたとみなして、何も保存しない（App\Http\Requests\Concerns\RequiresFormEnd）
     （JS が動かないときは、表をそのまま送る。項目が多すぎれば 2 で断るので、欠けたまま保存されることはない）
     使う変数
       $tables … まとめる表の、項目の名前の先頭（例：['student_ids', 'student_rooms'] なら、student_ids[] と student_rooms[12][1] など） --}}
<input type="hidden" name="{{ \App\Http\Middleware\UnpackLargeTables::END }}" value="1" data-large-tables="{{ implode(' ', $tables) }}">

@pushOnce('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        document.querySelectorAll('input[data-large-tables]').forEach((end) => {
            const tables = end.dataset.largeTables.split(' ');

            // formdata … ブラウザが送る項目を集め終わったときに出るイベント（ここで変えた中身が送られる。画面の入力欄は変わらない）
            end.form.addEventListener('formdata', ({ formData }) => {
                const packed = {};
                for (const [name, value] of [...formData]) {
                    // 例：student_rooms[12][1] → ['student_rooms', '12', '1']、student_ids[] → ['student_ids', '']
                    const keys = [name.split('[', 1)[0], ...[...name.matchAll(/\[([^\]]*)\]/g)].map((match) => match[1])];
                    if (keys.length === 1 || !tables.includes(keys[0])) continue;

                    let node = packed;
                    keys.forEach((key, i) => {
                        const at = key === '' ? Object.keys(node).length : key; // [] は、来た順に 0, 1, 2…
                        node[at] = i === keys.length - 1 ? value : (node[at] ?? {});
                        node = node[at];
                    });
                    formData.delete(name);
                }
                formData.set(@json(\App\Http\Middleware\UnpackLargeTables::FIELD), JSON.stringify(packed));

                // 最後まで届いた印は、いつもいちばん最後に送る
                formData.delete(end.name);
                formData.append(end.name, end.value);
            });
        });
    </script>
@endPushOnce
