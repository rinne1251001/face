{{-- 受講する授業：授業名・曜日・学年で検索して選ぶと、下の表に1行ずつ追加される欄
     （生徒の追加・編集の画面と、生徒の一斉追加の画面で使う。クラスの編集画面の「担当教師」と同じ動き）
     表のチェックが付いている授業だけが subject_ids[] で送信される
     $year               … 年度（ラベルに出す）
     $subjects           … その年度の授業（時間割の順。StudentController::subjectsOf()）
     $subjectOptions     … 検索の候補（StudentController::subjectOptions()）
     $selectedSubjectIds … 最初から表に出す授業の ID（チェックを付けた状態で出す）
     省略できるもの：
     $note               … ラベルの横の説明
     1つのページに1つだけ置く（入力欄・表の id が決まっているため。CSS と JS は1回だけ出す） --}}
<div class="input subject-picker">
    <label for="subject-search">受講する授業（{{ $year->label }}・未定なら空のまま） @isset($note)<span class="optional-note">{{ $note }}</span>@endisset</label>
    <div class="input-search">
        {{-- name を付けないので、検索の文字そのものは送信されない --}}
        <input type="search" id="subject-search" placeholder="授業名・曜日・学年で検索" autocomplete="off"
            role="combobox" aria-controls="subject-results" aria-expanded="false" aria-autocomplete="list">
        <ul id="subject-results" role="listbox" aria-label="検索結果"></ul>
    </div>

    <div class="table-container subject-table">
        <table>
            <thead>
                <tr><th>受講</th><th>授業名</th><th>曜日・時限</th><th>学年</th></tr>
            </thead>
            <tbody id="subject-rows">
                {{-- 最初から表に出す授業（$selectedSubjectIds）。時間割の順 --}}
                @foreach ($subjects->whereIn('id', $selectedSubjectIds) as $subject)
                    <tr data-id="{{ $subject->id }}">
                        <td>
                            <label class="checkbox">
                                <input type="checkbox" name="subject_ids[]" value="{{ $subject->id }}" checked aria-label="{{ $subject->name }}を受講する">
                                <svg><use href="#check" /></svg>
                            </label>
                        </td>
                        <td>{{ $subject->name }}</td>
                        <td>{{ $subject->schedule_label }}</td>
                        <td>{{ $subject->grade }}年</td>
                    </tr>
                @endforeach
                {{-- 行が1つもないときだけ出る（CSS の tbody:has(tr[data-id])） --}}
                <tr class="empty-row">
                    <td colspan="4">{{ $subjects->isEmpty() ? $year->label.'の授業が登録されていません' : 'まだ追加されていません' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

@pushOnce('styles')
    <style>
        .subject-picker .optional-note { color: var(--color-font-light); font-size: 12px; margin-left: 4px; font-weight: normal; }
        /* 検索欄と表のあいだ */
        .subject-table { margin-top: 10px; }
        .subject-table td:first-child { width: 1%; text-align: center; }
        /* チェックを外した授業（送信されない）は薄くする。チェックを付け直せば元に戻る */
        .subject-table tr:has(input[type="checkbox"]:not(:checked)) td:not(:first-child) { opacity: .45; text-decoration: line-through; }
        /* 1つでも行があれば「まだ追加されていません」を隠す */
        .subject-table tbody:has(tr[data-id]) .empty-row { display: none; }
        .subject-table .empty-row td { color: var(--color-font-light); text-align: center; }
        /* チェックボックスは見えなくしてあるので、キーボードで選んでいるときは丸に枠を出す */
        .subject-table .checkbox:has(:focus-visible) svg { outline: 2px solid var(--color-main); outline-offset: 2px; }
    </style>
@endPushOnce

@pushOnce('scripts')
    <script>
        // 受講する授業：授業名・曜日・学年で検索して選ぶと、下の表に追加する（クラスの編集画面の「担当教師」と同じ動き）
        //   ・入力欄を選ぶと候補が開く（文字が空なら全部。チェックが付いている授業は出さない）
        //   ・全角・半角、大文字・小文字、空白、ひらがな・カタカナの違いは無視して探す
        //   ・候補を押す／↑↓で選んで Enter で追加する（Enter でフォームは送信しない）
        //   ・送信されるのは、表のチェックが付いている授業だけ（subject_ids[]）
        //     チェックを外した行は薄くして残し、チェックを付け直せば元に戻る
        //     チェックを外した授業をもう一度検索して選んだときは、その行にチェックを付け直す
        document.addEventListener('DOMContentLoaded', () => {
            const search = document.getElementById('subject-search');
            const results = document.getElementById('subject-results');
            const rows = document.getElementById('subject-rows'); // 表の tbody
            if (!search || !results || !rows) return;

            const subjects = @json($subjectOptions); // [{ id, name, schedule, grade }]（時間割の順）
            const order = new Map(subjects.map((s, i) => [s.id, i])); // 行を時間割の順に並べるための番号
            let active = -1; // ↑↓キーで選んでいる候補の番号（-1 はどれも選んでいない）

            // 比べるための変換（全角・半角、大文字・小文字、空白、カタカナ → ひらがな をそろえる）
            const norm = (s) => String(s ?? '')
                .normalize('NFKC')
                .toLowerCase()
                .replace(/\s+/g, '')
                .replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60));

            const rowOf = (id) => rows.querySelector(`tr[data-id="${id}"]`);
            const checkedIds = () => [...rows.querySelectorAll('tr[data-id] input[type="checkbox"]:checked')].map((box) => Number(box.value));
            const options = () => [...results.querySelectorAll('li[role="option"]')];

            // 候補の一覧を作り直す（チェックが付いている授業は出さない。文字が空なら全部）
            function renderResults() {
                const word = norm(search.value);
                const chosen = checkedIds();
                const hits = subjects.filter((s) => !chosen.includes(s.id)
                    && [s.name, s.schedule, `${s.grade}年`].some((w) => norm(w).includes(word)));

                results.replaceChildren(...hits.map((s) => {
                    const li = document.createElement('li');
                    li.id = `subject-option-${s.id}`;
                    li.setAttribute('role', 'option');
                    li.setAttribute('aria-selected', 'false');
                    li.dataset.id = s.id;
                    const main = document.createElement('span');
                    main.textContent = s.name; // textContent なので、授業名に記号があっても安全
                    const small = document.createElement('span');
                    small.textContent = `${s.schedule}・${s.grade}年`;
                    li.append(main, small);
                    return li;
                }));

                if (hits.length === 0) {
                    const li = document.createElement('li');
                    li.className = 'empty';
                    li.textContent = subjects.length === 0 ? '授業がまだ登録されていません'
                        : chosen.length === subjects.length ? 'すべて追加済みです' : '見つかりません';
                    results.append(li);
                }
                search.setAttribute('aria-expanded', 'true');
                setActive(-1);
            }

            // 候補の一覧を閉じる（中身を空にすると、CSS の ul:has(> li) に当てはまらなくなって消える）
            function closeResults() {
                results.replaceChildren();
                search.setAttribute('aria-expanded', 'false');
                setActive(-1);
            }

            // ↑↓キーで選んでいる候補に印を付ける（端まで行ったら反対の端に回る）
            function setActive(index) {
                const list = options();
                active = index < 0 || list.length === 0 ? -1 : index % list.length;
                list.forEach((li, i) => {
                    li.classList.toggle('active', i === active);
                    li.setAttribute('aria-selected', i === active ? 'true' : 'false');
                });
                if (active >= 0) {
                    search.setAttribute('aria-activedescendant', list[active].id);
                    list[active].scrollIntoView({ block: 'nearest' });
                } else {
                    search.removeAttribute('aria-activedescendant');
                }
            }

            // 表の行を作る（Blade で並べた行と同じ形）
            function createRow(subject) {
                const tr = document.createElement('tr');
                tr.dataset.id = subject.id;

                const box = document.createElement('input');
                box.type = 'checkbox';
                box.name = 'subject_ids[]';
                box.value = subject.id;
                box.checked = true;
                box.setAttribute('aria-label', `${subject.name}を受講する`);
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
                use.setAttribute('href', '#check');
                svg.append(use);
                const label = document.createElement('label');
                label.className = 'checkbox';
                label.append(box, svg);

                const cells = [label, subject.name, subject.schedule, `${subject.grade}年`].map((content) => {
                    const td = document.createElement('td');
                    td.append(content); // 文字は append でテキストとして入る（HTML として読まれない）
                    return td;
                });
                tr.append(...cells);
                return tr;
            }

            // 表に追加する（チェックを外して残っている行なら、チェックを付け直す）
            function add(id) {
                const subject = subjects.find((s) => s.id === id);
                if (!subject) return;

                const row = rowOf(id);
                if (row) {
                    row.querySelector('input[type="checkbox"]').checked = true;
                } else {
                    // 時間割の順になる位置に入れる（後ろの行がなければ「まだ追加されていません」の行の前＝いちばん下）
                    const next = [...rows.querySelectorAll('tr[data-id]')]
                        .find((tr) => order.get(Number(tr.dataset.id)) > order.get(id));
                    rows.insertBefore(createRow(subject), next ?? rows.querySelector('.empty-row'));
                }
                search.value = '';
                // 追加したら候補の一覧を閉じる（開いたままだと、表が一覧に隠れて見えない）
                // 入力欄にはフォーカスが残るので、続けて文字を打てば、また一覧が開く
                closeResults();
            }

            // 入力欄を選んだとき・クリックしたとき・文字を打ったときに、候補の一覧を開く
            search.addEventListener('focus', renderResults);
            search.addEventListener('click', () => {
                if (results.children.length === 0) renderResults(); // 追加して閉じたあとに、もう一度クリックしたとき
            });
            search.addEventListener('input', renderResults);
            search.addEventListener('blur', () => search.setAttribute('aria-expanded', 'false'));

            search.addEventListener('keydown', (e) => {
                if (e.isComposing || e.keyCode === 229) return; // 日本語入力の変換中は何もしない
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (results.children.length === 0) renderResults(); // 閉じていたら開く
                    setActive(active + 1);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    const count = options().length;
                    setActive(active <= 0 ? count - 1 : active - 1); // いちばん上で↑なら、いちばん下へ
                } else if (e.key === 'Enter') {
                    e.preventDefault(); // Enter で生徒のフォームが送信されないようにする
                    const list = options();
                    // ↑↓で選んだ候補、なければ（文字を入れているときだけ）いちばん上の候補を追加する
                    const target = list[active] ?? (search.value.trim() !== '' ? list[0] : null);
                    if (target) add(Number(target.dataset.id));
                } else if (e.key === 'Escape') {
                    e.preventDefault(); // type="search" の「文字を消す」動きと重ならないように
                    search.value = '';
                    closeResults();
                }
            });

            // 候補を押しても入力欄からフォーカスが外れないようにする（外れると一覧が閉じて、クリックが届かない）
            results.addEventListener('mousedown', (e) => {
                if (e.target.closest('li[role="option"]')) e.preventDefault();
            });
            results.addEventListener('click', (e) => {
                const li = e.target.closest('li[role="option"]');
                if (li) add(Number(li.dataset.id));
            });
        });
    </script>
@endPushOnce