{{-- 授業の画面の「生徒入力」：受講生の表
     ・基本入力の「学科」（学科と学年の組）・「クラス」を選ぶと、その生徒が全員、チェックを付けて表に入る（外すと、それで入った生徒も表から外れる）
       学科とクラスの両方で入る生徒は、片方を外しても、もう片方が選んであれば残る
     ・名前・フリガナ・学籍番号・クラス名で検索して、1人ずつ足すこともできる（検索して足した生徒は、学科・クラスを外しても残る）
     ・チェックを外した生徒は受講生にしない（行は薄くして残し、チェックを付け直せば元に戻る）
     ・授業がある曜日ごとに、時間割入力の「教室と担当教師」の行で選んだ教室から、その生徒の教室を選べる
       最初に入る教室（自動）：そのクラスの行の教室 → なければ、その曜日の教室が1つだけならその教室 → それもなければ「指定なし」
       自動で入った教室は、時間割入力で教室を変えると一緒に変わる。手で選んだ教室（「指定なし」も）は、そのまま
     ・受講の開始日：年度の途中から受ける生徒は、その日を入れる（それより前のコマは、欠席に数えない）。空なら年度の最初から
       これから足す生徒には、$defaultStart を最初に入れておく（もう出欠を取り始めている授業なら今日、まだなら空）
     ・チェックを外した生徒は、受講をやめる（それまでの出欠は残る）。「登録の間違い」にチェックを付けると、最初から受けていなかったことにする
     送信するもの：students_listed（この表がある印）、student_ids[]（チェックした生徒）、student_starts[生徒ID]（受講の開始日）、
                   student_rooms[生徒ID][曜日]（選んだ教室）、students_before（画面を開いたときの受講生）、students_never（登録の間違い）
     使う変数（SubjectController::formData()）
       $studentOptions     … 検索の候補 [{ id, name, furigana, number, group, class_id, class }]（クラスの順 → 学籍番号の順。group は学科と学年の組の番号）
       $selectedStudentIds … 最初からチェックを付けて出す生徒（いまの受講生。入力エラーで戻ってきたときは、さっきの入力）
       $studentRooms       … 受講生ごとの教室（生徒ID => 曜日 => 教室ID）
       $studentStarts      … 受講を始めた日（生徒ID => 日付。年度の最初からなら ''）
       $defaultStart       … これから足す生徒の、受講の開始日の初期値（年度の最初からなら ''）
       $studentsBefore     … 画面を開いたときの受講生（JSON）。保存するときに、いまの受講生と違えば断る（SyncSubjectStudents）
       $schedulesBefore    … 画面を開いたときの、クラスと、教室と担当教師の行・受講生ごとの教室（JSON）
                             保存するときに、この画面で変えていない値は、いま保存してある値のままにする（OpenedSubject::merge()）
     この画面の #group-chips（学科）・#class-chips（クラス）と #schedule-list（曜日と教室）を読むので、授業の画面でだけ使う --}}
<div class="input student-picker">
    {{-- この表から送ったことの印（これがない保存では、受講生はいままでどおりクラスで決める） --}}
    <input type="hidden" name="students_listed" value="1">
    <input type="hidden" name="students_before" autocomplete="off" value="{{ $studentsBefore }}">
    <input type="hidden" name="schedules_before" id="schedules-before" autocomplete="off" value="{{ $schedulesBefore }}">

    <label for="student-search">受講生 <span class="optional-note">学科・クラスを選ぶと、その生徒が全員入ります。チェックを外した生徒は受講生になりません</span></label>
    <div class="input-search">
        {{-- name を付けないので、検索の文字そのものは送信されない --}}
        <input type="search" id="student-search" placeholder="名前・フリガナ・学籍番号・クラスで検索して追加" autocomplete="off"
            role="combobox" aria-controls="student-results" aria-expanded="false" aria-autocomplete="list">
        <ul id="student-results" role="listbox" aria-label="検索結果"></ul>
    </div>
    <p class="hint">
        教室は、時間割入力の「教室と担当教師」で選んだ教室から、曜日ごとに選べます。
        クラスの生徒にはそのクラスの教室が、教室が1つだけの曜日はその教室が、最初から入ります（変えられます）。
    </p>
    <p class="hint">
        受講の開始日は、年度の途中から受ける生徒だけ入れます（空なら年度の最初から）。開始日より前の授業は、欠席に数えません。
        @if ($defaultStart !== '')
            この授業はもう出欠を取り始めているため、追加した生徒には今日の日付が入ります。チェックを外した生徒は、きのうまで受講したことになり、それまでの出欠は残ります。
        @endif
    </p>

    <div class="table-container student-table">
        <table>
            <thead>
                {{-- 曜日ごとの教室の列は、時間割入力でチェックした曜日に合わせて、下の JS が足す --}}
                <tr><th>受講</th><th>名前</th><th>学籍番号</th><th>クラス</th><th>受講の開始日</th></tr>
            </thead>
            {{-- 行は下の JS が作る（クラスの生徒を入れたり外したりするのと、曜日の列を合わせるため） --}}
            <tbody id="student-rows">
                {{-- 行が1つもないときだけ出る（CSS の tbody:has(tr[data-id])） --}}
                <tr class="empty-row"><td colspan="5">まだ受講生がいません。基本入力の「学科」「クラス」を選ぶか、検索して追加してください</td></tr>
            </tbody>
        </table>
    </div>
    <p class="student-count">受講生 <span id="student-count">0</span>人</p>
    @if ($subject->exists && $defaultStart !== '')
        <label class="checkbox">
            <input type="checkbox" name="students_never" value="1" @checked(old('students_never'))>
            <svg><use href="#check" /></svg>
            チェックを外した生徒は、登録の間違いとして、最初から受講していなかったことにする
        </label>
    @endif
</div>

@pushOnce('styles')
    <style nonce="{{ Vite::cspNonce() }}">
        .student-picker .optional-note { color: var(--color-font-light); font-size: 12px; margin-left: 4px; font-weight: normal; }
        .student-table { margin-top: 4px; }
        .student-table td:first-child { width: 1%; text-align: center; }
        /* フリガナは名前の下に小さく */
        .student-table td small { display: block; font-size: .75em; color: var(--color-font-light); }
        /* チェックを外した生徒（受講生にしない）は薄くして横線を引く。チェックを付け直せば元に戻る */
        .student-table tr:has(input[name="student_ids[]"]:not(:checked)) td:not(:first-child) { opacity: .45; text-decoration: line-through; }
        .student-table tr:has(input[name="student_ids[]"]:not(:checked)) select { text-decoration: line-through; }
        /* 1人でも行があれば「まだ受講生がいません」を隠す */
        .student-table tbody:has(tr[data-id]) .empty-row { display: none; }
        .student-table .empty-row td { color: var(--color-font-light); text-align: center; white-space: normal; }
        /* チェックボックスは見えなくしてあるので、キーボードで選んでいるときは丸に枠を出す */
        .student-table .checkbox:has(:focus-visible) svg { outline: 2px solid var(--color-main); outline-offset: 2px; }
        /* 曜日ごとの教室（時間割入力の教室の選択欄と同じ枠） */
        .student-table select { border: 1.5px solid #ececf1; border-radius: 5px; padding: 4px 6px; max-width: 100%; }
        .student-table select:is(:hover, :focus) { border-color: var(--color-main); }
        .student-table input[type="date"] { border: 1.5px solid #ececf1; border-radius: 5px; padding: 3px 6px; width: auto; }
        .student-table input[type="date"]:is(:hover, :focus) { border-color: var(--color-main); }
        .student-count { margin-top: 6px; text-align: right; font-size: .9em; font-weight: bold; color: var(--color-main); }
    </style>
@endPushOnce

@pushOnce('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 受講生の表（このファイルのいちばん上の説明を参照）
        document.addEventListener('DOMContentLoaded', () => {
            const search = document.getElementById('student-search');
            const results = document.getElementById('student-results');
            const rows = document.getElementById('student-rows'); // 表の tbody
            if (!search || !results || !rows) return;

            const head = rows.closest('table').querySelector('thead tr');
            const countEl = document.getElementById('student-count');
            const groupChips = document.getElementById('group-chips');     // 基本入力の「学科」で選んだ、学科と学年の組
            const classChips = document.getElementById('class-chips');     // 基本入力の「クラス」で選んだクラス
            const scheduleList = document.getElementById('schedule-list'); // 時間割入力の曜日と「教室と担当教師」の行
            const emptyRow = rows.querySelector('.empty-row');

            const students = @json($studentOptions); // [{ id, name, furigana, number, group, class_id, class }]（クラスの順 → 学籍番号の順）
            const byId = new Map(students.map((s) => [s.id, s]));
            const order = new Map(students.map((s, i) => [s.id, i])); // 行を、この順に並べるための番号
            const dayNames = @json(\App\Models\Subject::DAYS); // { 1: '月', 2: '火', … }
            const FIXED_COLUMNS = 5; // 受講・名前・学籍番号・クラス・受講の開始日（このあとに曜日ごとの教室の列が続く）
            // 受講を始めた日（生徒ID => 日付。年度の最初からなら ''）。ここにない生徒は、これから足す生徒（defaultStart を入れておく）
            const starts = new Map(Object.entries(@json($studentStarts)).map(([id, day]) => [Number(id), day]));
            const defaultStart = @json($defaultStart);
            // 生徒ID => { 曜日: 教室ID }（手で選んだ教室と、保存してあった教室。'' は手で「指定なし」を選んだ印）
            //   ここにない生徒・曜日は「自動」（autoRoom()。時間割入力で教室を変えると、一緒に変わる）
            //   曜日の列を作り直しても消えないように、ここで覚えておく
            const chosenRooms = new Map(Object.entries(@json($studentRooms)).map(([id, days]) => [Number(id), { ...days }]));
            // 「生徒ID-曜日」：保存してあった教室を、自動の教室と比べ終わったセル（最初に教室が選べるようになったときに1回だけ比べる）
            const settled = new Set();
            let active = -1; // ↑↓キーで選んでいる候補の番号（-1 はどれも選んでいない）

            // 比べるための変換（全角・半角、大文字・小文字、空白、カタカナ → ひらがな をそろえる）
            const norm = (s) => String(s ?? '')
                .normalize('NFKC')
                .toLowerCase()
                .replace(/\s+/g, '')
                .replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60));

            // 基本入力で選んである学科・クラス（番号の集まり）と、その生徒が、そのどれかに入っているか
            const chipIds = (chips) => new Set(chips ? [...chips.querySelectorAll('.chip')].map((chip) => Number(chip.dataset.id)) : []);
            const picked = () => ({ groups: chipIds(groupChips), classes: chipIds(classChips) });
            const isIn = (student, { groups, classes }) => groups.has(student.group) || classes.has(student.class_id);
            const days = () => scheduleList
                ? [...scheduleList.querySelectorAll('input[name="days[]"]:checked')].map((box) => Number(box.value)).sort((a, b) => a - b)
                : [];
            const rowOf = (id) => rows.querySelector(`tr[data-id="${id}"]`);
            const boxOf = (tr) => tr.querySelector('input[name="student_ids[]"]');
            const checkedIds = () => [...rows.querySelectorAll('input[name="student_ids[]"]:checked')].map((box) => Number(box.value));
            const options = () => [...results.querySelectorAll('li[role="option"]')];

            // その曜日に選べる教室（時間割入力の「教室と担当教師」の行で選んである教室。同じ教室は1つにまとめる）
            function roomsOn(day) {
                const found = new Map(); // 教室ID => 教室名
                scheduleList?.querySelectorAll(`.room-list[data-day="${day}"] [data-field="classroom_id"]`).forEach((select) => {
                    if (select.value !== '' && !found.has(select.value)) {
                        found.set(select.value, select.selectedOptions[0]?.textContent ?? '');
                    }
                });
                return [...found].map(([id, name]) => ({ id: Number(id), name }));
            }

            // 自動で入れる教室（教室ID。なければ null）
            //   1. その生徒のクラスの行（時間割入力の「教室と担当教師」で、そのクラスの行）の教室
            //   2. その曜日に選べる教室が1つだけなら、その教室
            function autoRoom(classId, day, choices) {
                if (classId !== '') {
                    const classRow = scheduleList?.querySelector(
                        `.room-list[data-day="${day}"] .room-row[data-class-id="${classId}"] [data-field="classroom_id"]`,
                    );
                    if (classRow && classRow.value !== '') return Number(classRow.value);
                }
                return choices.length === 1 ? choices[0].id : null;
            }

            // ---- 表の行 ----
            // source … picked（学科・クラスを選んで入った生徒。選んだものを外すと一緒に外れる）／ manual（検索して足した生徒）
            function createRow(student, source, checked) {
                const tr = document.createElement('tr');
                tr.dataset.id = student.id;
                tr.dataset.source = source;
                tr.dataset.classId = student.class_id ?? '';

                const box = document.createElement('input');
                box.type = 'checkbox';
                box.name = 'student_ids[]';
                box.value = student.id;
                box.checked = checked;
                box.setAttribute('aria-label', `${student.name}を受講生にする`);
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
                use.setAttribute('href', '#check');
                svg.append(use);
                const label = document.createElement('label');
                label.className = 'checkbox';
                label.append(box, svg);

                const name = document.createElement('td');
                const kana = document.createElement('small');
                kana.textContent = student.furigana; // textContent なので、名前に記号があっても安全
                name.append(student.name, kana);     // 文字は append でテキストとして入る（HTML として読まれない）

                const cell = (content) => {
                    const td = document.createElement('td');
                    td.append(content);
                    return td;
                };
                const start = document.createElement('input');
                start.type = 'date';
                start.name = `student_starts[${student.id}]`;
                start.min = @json($year->start_date->toDateString());
                start.max = @json($year->end_date->toDateString());
                start.value = starts.get(student.id) ?? defaultStart;
                start.setAttribute('aria-label', `${student.name}の受講の開始日`);
                tr.append(cell(label), name, cell(student.number), cell(student.class || '未定'), cell(start));
                return tr;
            }

            // クラスの順 → 学籍番号の順になる位置に入れる（後ろの行がなければ、いちばん下）
            function insertRow(tr) {
                const id = Number(tr.dataset.id);
                const next = [...rows.querySelectorAll('tr[data-id]')]
                    .find((other) => order.get(Number(other.dataset.id)) > order.get(id));
                rows.insertBefore(tr, next ?? emptyRow);
            }

            // ---- 曜日ごとの教室の列（時間割入力でチェックした曜日と、その曜日の教室に合わせて作り直す） ----
            function renderColumns() {
                const list = days();
                head.querySelectorAll('.day-col').forEach((th) => th.remove());
                list.forEach((day) => {
                    const th = document.createElement('th');
                    th.className = 'day-col';
                    th.textContent = `${dayNames[day]}曜の教室`;
                    head.append(th);
                });

                const roomsByDay = new Map(list.map((day) => [day, roomsOn(day)]));
                rows.querySelectorAll('tr[data-id]').forEach((tr) => {
                    tr.querySelectorAll('.day-col').forEach((td) => td.remove());
                    const id = Number(tr.dataset.id);
                    const saved = chosenRooms.get(id) ?? {};
                    list.forEach((day) => {
                        const td = document.createElement('td');
                        td.className = 'day-col';
                        const choices = roomsByDay.get(day);
                        if (choices.length === 0) {
                            // その曜日の教室を、時間割入力でまだ1つも選んでいない
                            td.textContent = '－';
                            td.title = '時間割入力で、この曜日の教室を選ぶと選べます';
                        } else {
                            const select = document.createElement('select');
                            select.name = `student_rooms[${id}][${day}]`;
                            select.dataset.day = day;
                            select.setAttribute('aria-label', `${byId.get(id)?.name ?? ''} ${dayNames[day]}曜の教室`);
                            select.append(new Option('指定なし', ''), ...choices.map((room) => new Option(room.name, room.id)));

                            const auto = autoRoom(tr.dataset.classId, day, choices);
                            const key = `${id}-${day}`;
                            // 保存してあった教室が自動の教室と同じなら、「自動」に戻す（時間割入力でクラスの教室を変えたときに、一緒に変わるように）
                            if (!settled.has(key) && Object.hasOwn(saved, day) && saved[day] !== '' && Number(saved[day]) === auto) {
                                delete saved[day];
                            }
                            settled.add(key);

                            const value = Object.hasOwn(saved, day) ? saved[day] : auto;
                            select.value = value === null ? '' : String(value);
                            // 選んであった教室を、時間割入力で消したとき：自動の教室を見せる（覚えている値は残すので、教室を戻せば元に戻る）
                            if (select.selectedIndex < 0) select.value = auto === null ? '' : String(auto);
                            td.append(select);
                        }
                        tr.append(td);
                    });
                });
                emptyRow.firstElementChild.colSpan = FIXED_COLUMNS + list.length;
                refresh();
            }

            // 受講生の人数と、チェックを外した生徒の開始日・教室（受講生にしない生徒の分は送らないので、選べなくする）
            function refresh() {
                rows.querySelectorAll('tr[data-id]').forEach((tr) => {
                    const enrolled = boxOf(tr).checked;
                    tr.querySelectorAll('select, input[type="date"]').forEach((field) => { field.disabled = !enrolled; });
                });
                if (countEl) countEl.textContent = checkedIds().length;
            }

            // ---- 学科・クラス：基本入力で足したら、その生徒を全員入れる。外したら、それで入った生徒を外す ----
            let known = picked();
            const minus = (a, b) => new Set([...a].filter((id) => !b.has(id)));
            const difference = (a, b) => ({ groups: minus(a.groups, b.groups), classes: minus(a.classes, b.classes) });
            const isEmpty = ({ groups, classes }) => groups.size === 0 && classes.size === 0;
            function syncPicked() {
                const now = picked();
                const added = difference(now, known);
                const removed = difference(known, now);
                known = now;
                if (isEmpty(added) && isEmpty(removed)) return;

                // 外した学科・クラスの生徒（それで入った行だけ。検索して足した生徒と、まだ選んである学科・クラスの生徒は残す）
                rows.querySelectorAll('tr[data-source="picked"]').forEach((tr) => {
                    const student = byId.get(Number(tr.dataset.id));
                    if (isIn(student, removed) && !isIn(student, now)) tr.remove();
                });
                // 足した学科・クラスの生徒を、全員チェックを付けて入れる（すでに表にいれば、チェックを付け直す）
                students.filter((s) => isIn(s, added)).forEach((s) => {
                    const tr = rowOf(s.id);
                    if (tr) {
                        boxOf(tr).checked = true;
                    } else {
                        insertRow(createRow(s, 'picked', true));
                    }
                });
                renderColumns();
            }
            // 選んだものの一覧（チップ）が増えたり減ったりしたら（授業の画面の JS が、チップを足したり消したりする）
            [groupChips, classChips].forEach((chips) => {
                if (chips) new MutationObserver(syncPicked).observe(chips, { childList: true });
            });

            // 時間割入力で、曜日のチェック・教室を変えたり、「教室と担当教師」の行を足したり消したりしたら、列を作り直す
            // （同じタイミングでいくつも変わることがあるので、まとめて1回だけ作り直す）
            let timer = null;
            const scheduleRender = () => {
                clearTimeout(timer);
                timer = setTimeout(renderColumns, 0);
            };
            if (scheduleList) {
                scheduleList.addEventListener('change', scheduleRender);
                new MutationObserver(scheduleRender).observe(scheduleList, { childList: true, subtree: true });
            }

            // 表の中：チェックを付けた・外した、教室を選んだ
            rows.addEventListener('change', (e) => {
                const select = e.target.closest('select[data-day]');
                if (select) {
                    const id = Number(select.closest('tr').dataset.id);
                    const saved = chosenRooms.get(id) ?? {};
                    // 手で選んだ教室は、自動では変えない（「指定なし」を選んだときも、'' として覚えておく）
                    saved[select.dataset.day] = select.value === '' ? '' : Number(select.value);
                    chosenRooms.set(id, saved);
                }
                refresh();
            });

            // ---- 検索して1人ずつ足す（クラスの編集画面の「担当教師」と同じ動き） ----
            const LIMIT = 50; // 候補は多くても50人まで出す（何百人も並ぶと探しにくいので、文字を入れて絞り込んでもらう）

            function renderResults() {
                const word = norm(search.value);
                const chosen = new Set(checkedIds());
                const hits = students.filter((s) => !chosen.has(s.id)
                    && [s.name, s.furigana, s.number, s.class].some((w) => norm(w).includes(word)));

                results.replaceChildren(...hits.slice(0, LIMIT).map((s) => {
                    const li = document.createElement('li');
                    li.id = `student-option-${s.id}`;
                    li.setAttribute('role', 'option');
                    li.setAttribute('aria-selected', 'false');
                    li.dataset.id = s.id;
                    const main = document.createElement('span');
                    main.textContent = s.name;
                    const small = document.createElement('span');
                    small.textContent = `${s.number}・${s.class || 'クラス未定'}`;
                    li.append(main, small);
                    return li;
                }));

                const note = hits.length === 0
                    ? (students.length === 0 ? '生徒が登録されていません' : chosen.size === students.length ? '全員追加済みです' : '見つかりません')
                    : hits.length > LIMIT ? `ほかに${hits.length - LIMIT}人います。名前などを入れて絞り込んでください` : null;
                if (note !== null) {
                    const li = document.createElement('li');
                    li.className = 'empty';
                    li.textContent = note;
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

            // 表に足す（チェックを外して残っている行なら、チェックを付け直す）
            function add(id) {
                const student = byId.get(id);
                if (!student) return;
                const tr = rowOf(id);
                if (tr) {
                    boxOf(tr).checked = true;
                    refresh();
                } else {
                    insertRow(createRow(student, 'manual', true));
                    renderColumns();
                }
                search.value = '';
                // 追加したら候補の一覧を閉じる（開いたままだと、表が一覧に隠れて見えない）
                closeResults();
            }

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
                    e.preventDefault(); // Enter で授業のフォームが送信されないようにする
                    const list = options();
                    // ↑↓で選んだ候補、なければ（文字を入れているときだけ）いちばん上の候補を足す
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

            // ---- 最初の表示 ----
            //   いまの受講生（入力エラーで戻ってきたときは、さっきチェックしていた生徒）にチェックを付けて並べる
            //   選んである学科・クラスの生徒で受講生でない生徒は、チェックを外した行で並べる（クラスの一部だけが受ける授業）
            const selected = new Set(@json($selectedStudentIds));
            students.forEach((s) => {
                const inPicked = isIn(s, known);
                if (selected.has(s.id)) {
                    insertRow(createRow(s, inPicked ? 'picked' : 'manual', true));
                } else if (inPicked) {
                    insertRow(createRow(s, 'picked', false));
                }
            });
            renderColumns();

            // 画面を開いたときに出していた教室を、schedules_before にも入れる（まだ保存していない「自動」の教室は、ここで決まるため）
            //   入れておかないと、この画面で変えていない自動の教室を「変えた」とみなして、生徒の画面で選んだ教室を上書きしてしまう
            //   時間割入力の教室の欄は、授業の画面の JS があとから並べるので、それに合わせて列を作り直したあと（load のあと）に入れる
            window.addEventListener('load', () => setTimeout(() => {
                const beforeInput = document.getElementById('schedules-before');
                const openedIds = new Set(JSON.parse(document.querySelector('input[name="students_before"]').value));
                const before = JSON.parse(beforeInput.value);
                rows.querySelectorAll('.day-col select').forEach((select) => {
                    const id = Number(select.closest('tr').dataset.id);
                    if (openedIds.has(id)) (before.student_rooms[id] ??= {})[select.dataset.day] ??= select.value;
                });
                beforeInput.value = JSON.stringify(before);
            }, 0));
        });
    </script>
@endPushOnce