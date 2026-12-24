{{-- 授業を選ぶ欄：授業名・曜日・学年で検索して選ぶと、下の表に1行ずつ追加される
     （生徒の追加・編集・一斉追加とクラスの追加・編集の「受講する授業」、教師の追加・編集の「担当授業」で使う。クラスの編集画面の「担当教師」と同じ動き）
     表のチェックが付いている授業だけが subject_ids[] で送信される
     $year               … 年度（ラベルに出す）
     $subjects           … その年度の授業（時間割の順。schedules を読み込んでおく）。検索の候補も、ここから作る
     $selectedSubjectIds … 最初から表に出す授業の ID（チェックを付けた状態で出す）
     省略できるもの：
     $label              … ラベル（省略すると「受講する授業（2026年度・未定なら空のまま）」）
     $verb               … チェックの意味（省略すると「受講」。表の見出しと、読み上げの「〇〇を受講する」に使う）
     $note               … ラベルの横の説明
     $withRooms          … true なら「教室」の列を出す（生徒の追加・編集の画面は、授業がある曜日ごとに、その生徒の教室を選ぶ
                           クラスの追加・編集の画面は、そのクラスの教室 ＝ 時間割入力の、そのクラスの行の教室を選ぶ）
                           選べるのは、その授業の時間割入力の「教室と担当教師」の行の教室。subject_rooms[授業ID][曜日] で送信する
                           最初に入る教室（自動）：生徒のクラスの行の教室 → なければ、その曜日の教室が1つだけならその教室 → それもなければ「指定なし」
                           自動で入った教室は、クラスを選び直すと一緒に変わる。手で選んだ教室（「指定なし」も）は、そのまま
     $roomsOfClass       … true なら、選ぶのは生徒の教室ではなく、クラスの教室（クラスの追加・編集の画面）
                           クラスごとに決めない授業（rooms_by_class が false。クラスが混ざった授業）は、教室を選べないので、授業の教室の名前だけを出す
     $subjectRooms       … 保存してある教室（授業ID => 曜日 => 教室ID。$withRooms のときだけ使う）
                           教室ID の代わりに '' なら、手で「指定なし」にしたのと同じ（自動の教室を入れない。クラスの画面で、教室のない行に使う）
     $subjectsBefore     … 画面を開いたときの、授業と教室（JSON。OpenedSubjects::toJson()。生徒・クラスの編集の画面だけ）
                           ほかの画面で足した授業を、知らせずに外してしまわないように、この画面で変えた分だけを保存する
     $classSelect        … 生徒のクラスの選択欄の id（自動の教室に使う。省略すると 'school_class_id'。その欄がない画面では、クラスの行の教室は自動で入らない）
     $subjects に schedules.rooms.classroom を読み込んでおく（$withRooms のとき。StudentController::subjectsOf()）
     1つのページに1つだけ置く（入力欄・表の id が決まっているため。CSS と JS は1回だけ出す） --}}
@php
    $pickerVerb = $verb ?? '受講';
    $pickerWithRooms = (bool) ($withRooms ?? false);
    // 授業ID => 授業がある曜日ごとの [曜日, 曜日名, 選べる教室, クラスID => そのクラスの行の教室]（JS に渡す）
    $pickerRooms = $pickerWithRooms
        ? $subjects->mapWithKeys(fn ($subject) => [$subject->id => $subject->schedules->sortBy('day_of_week')->map(fn ($schedule) => [
            'day' => $schedule->day_of_week,
            'fixed' => ($roomsOfClass ?? false) && ! $subject->rooms_by_class, // クラスの画面で、クラスごとに教室を決めない授業
            'label' => \App\Models\Subject::DAYS[$schedule->day_of_week] ?? '',
            'rooms' => $schedule->rooms->whereNotNull('classroom_id')->unique('classroom_id')
                ->map(fn ($room) => ['id' => $room->classroom_id, 'name' => $room->classroom->name ?? ''])->values(),
            'classRooms' => $schedule->rooms->whereNotNull('school_class_id')->whereNotNull('classroom_id')
                ->mapWithKeys(fn ($room) => [$room->school_class_id => $room->classroom_id]),
        ])->values()])
        : collect();
    $pickerSaved = $pickerWithRooms ? ($subjectRooms ?? []) : [];
    // 検索の候補（JS に渡す。時間割の順で、表に追加した行もこの順に並ぶ）
    $pickerOptions = $subjects->map(fn ($subject) => [
        'id' => $subject->id,
        'name' => $subject->name,
        'schedule' => $subject->schedule_label, // 「月曜 1限・水曜 3〜5限」（決まっていなければ「不定期」）
        'grade' => $subject->grade,
    ])->values();
@endphp
<div class="input subject-picker">
    @if ($pickerWithRooms)
        {{-- 教室の列がある印（これがない保存では、教室は変えない） --}}
        <input type="hidden" name="subject_rooms_listed" value="1">
    @endif
    @isset($subjectsBefore)
        {{-- 画面を開いたときの、授業と教室（編集の画面）。保存するときに、この画面で変えた分だけを反映する --}}
        <input type="hidden" name="subjects_before" id="subjects-before" autocomplete="off" value="{{ $subjectsBefore }}">
    @endisset
    <label for="subject-search">{{ $label ?? '受講する授業（'.$year->label.'・未定なら空のまま）' }} @isset($note)<span class="optional-note">{{ $note }}</span>@endisset</label>
    <div class="input-search">
        {{-- name を付けないので、検索の文字そのものは送信されない --}}
        <input type="search" id="subject-search" placeholder="授業名・曜日・学年で検索" autocomplete="off"
            role="combobox" aria-controls="subject-results" aria-expanded="false" aria-autocomplete="list">
        <ul id="subject-results" role="listbox" aria-label="検索結果"></ul>
    </div>
    @if ($pickerVerb === '受講')
        <p class="hint">
            もう出欠を取り始めている授業は、追加すると今日から、外すときのうまで受講したことになります（受講する前の授業は欠席に数えません。それまでの出欠は残ります）。
            受講の開始日は、授業の編集の「生徒入力」で変えられます。
        </p>
    @endif

    <div class="table-container subject-table">
        <table>
            <thead>
                <tr><th>{{ $pickerVerb }}</th><th>授業名</th><th>曜日・時限</th><th>学年</th>@if ($pickerWithRooms)<th>教室</th>@endif</tr>
            </thead>
            {{-- data-verb … JS で追加する行の読み上げ（「〇〇を担当する」など）に使う
                 data-rooms … 「教室」の列を出すか。data-class-select … 自動の教室に使う、生徒のクラスの選択欄の id
                 教室の列のマスは JS が作る（クラスを選び直したときに、自動の教室を入れ直すため） --}}
            <tbody id="subject-rows" data-verb="{{ $pickerVerb }}" data-rooms="{{ $pickerWithRooms ? '1' : '0' }}" data-class-select="{{ $classSelect ?? 'school_class_id' }}">
                {{-- 最初から表に出す授業（$selectedSubjectIds）。時間割の順 --}}
                @foreach ($subjects->whereIn('id', $selectedSubjectIds) as $subject)
                    <tr data-id="{{ $subject->id }}">
                        <td>
                            <label class="checkbox">
                                <input type="checkbox" name="subject_ids[]" value="{{ $subject->id }}" checked aria-label="{{ $subject->name }}を{{ $pickerVerb }}する">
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
                    <td colspan="{{ $pickerWithRooms ? 5 : 4 }}">{{ $subjects->isEmpty() ? $year->label.'の授業が登録されていません' : 'まだ追加されていません' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

@pushOnce('styles')
    <style nonce="{{ Vite::cspNonce() }}">
        .subject-picker .optional-note { color: var(--color-font-light); font-size: 12px; margin-left: 4px; font-weight: normal; }
        .subject-picker .hint { color: var(--color-font-light); font-size: .85em; padding: 6px 2px 0; }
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
        /* 教室の列：授業がある曜日ごとに「月 [教室]」を縦に並べる */
        .subject-table .room-cell { display: grid; grid-template-columns: auto 1fr; gap: 4px 8px; align-items: center; justify-content: start; }
        .subject-table .room-cell select { border: 1.5px solid #ececf1; border-radius: 5px; padding: 4px 6px; max-width: 100%; }
        .subject-table .room-cell select:is(:hover, :focus) { border-color: var(--color-main); }
        .subject-table tr:has(input[type="checkbox"]:not(:checked)) .room-cell select { text-decoration: line-through; }
    </style>
@endPushOnce

@pushOnce('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 受講する授業：授業名・曜日・学年で検索して選ぶと、下の表に追加する（クラスの編集画面の「担当教師」と同じ動き）
        //   ・入力欄を選ぶと候補が開く（文字が空なら全部。チェックが付いている授業は出さない）
        //   ・全角・半角、大文字・小文字、空白、ひらがな・カタカナの違いは無視して探す
        //   ・候補を押す／↑↓で選んで Enter で追加する（Enter でフォームは送信しない）
        //   ・送信されるのは、表のチェックが付いている授業だけ（subject_ids[]）
        //     チェックを外した行は薄くして残し、チェックを付け直せば元に戻る
        //     チェックを外した授業をもう一度検索して選んだときは、その行にチェックを付け直す
        //   ・教室の列（data-rooms="1" のとき）：授業がある曜日ごとに、その生徒の教室を選ぶ（いちばん上の説明を参照）
        document.addEventListener('DOMContentLoaded', () => {
            const search = document.getElementById('subject-search');
            const results = document.getElementById('subject-results');
            const rows = document.getElementById('subject-rows'); // 表の tbody
            if (!search || !results || !rows) return;

            const subjects = @json($pickerOptions); // [{ id, name, schedule, grade }]（時間割の順）
            const verb = rows.dataset.verb || '受講'; // チェックの意味（受講・担当）
            const order = new Map(subjects.map((s, i) => [s.id, i])); // 行を時間割の順に並べるための番号
            let active = -1; // ↑↓キーで選んでいる候補の番号（-1 はどれも選んでいない）

            // ---- 教室の列 ----
            const withRooms = rows.dataset.rooms === '1';
            const subjectRooms = @json($pickerRooms); // { 授業ID: [{ day, fixed, label, rooms: [{ id, name }], classRooms: { クラスID: 教室ID } }] }
            // 授業ID => { 曜日: 教室ID }（手で選んだ教室と、保存してあった教室。'' は手で「指定なし」を選んだ印）
            //   ここにない授業・曜日は「自動」（autoRoom()。クラスを選び直すと、一緒に変わる）
            const chosenRooms = new Map(Object.entries(@json($pickerSaved)).map(([id, days]) => [Number(id), { ...days }]));
            // 「授業ID-曜日」：保存してあった教室を、自動の教室と比べ終わったマス（最初に表示したときに1回だけ比べる）
            const settled = new Set();
            const classSelect = document.getElementById(rows.dataset.classSelect || 'school_class_id'); // 生徒のクラス

            // 自動で入れる教室（教室ID。なければ null）
            //   1. 生徒のクラスの行（その授業の時間割入力の「教室と担当教師」で、そのクラスの行）の教室
            //   2. その曜日に選べる教室が1つだけなら、その教室
            function autoRoom(info) {
                const classId = classSelect?.value ?? '';
                if (classId !== '' && info.classRooms[classId] !== undefined) return Number(info.classRooms[classId]);
                return info.rooms.length === 1 ? info.rooms[0].id : null;
            }

            // その行の「教室」のマスを作り直す
            function renderRooms(tr) {
                if (!withRooms) return;
                tr.querySelector('.room-td')?.remove();
                const id = Number(tr.dataset.id);
                const td = document.createElement('td');
                td.className = 'room-td';
                const cell = document.createElement('div');
                cell.className = 'room-cell';
                const days = subjectRooms[id] ?? [];
                const saved = chosenRooms.get(id) ?? {};

                days.forEach((info) => {
                    const label = document.createElement('span');
                    label.textContent = info.label;
                    if (info.rooms.length === 0) {
                        // その曜日の教室を、授業の時間割入力でまだ1つも選んでいない
                        const none = document.createElement('span');
                        none.textContent = '－';
                        none.title = '授業の画面の時間割入力で、この曜日の教室を選ぶと選べます';
                        cell.append(label, none);
                        return;
                    }
                    if (info.fixed) {
                        // クラスごとに教室を決めない授業（クラスの画面だけ）：授業の教室の名前だけを出す（送らない）
                        const names = document.createElement('span');
                        names.textContent = info.rooms.map((room) => room.name).join('・');
                        names.title = 'クラスごとに教室を決めない授業です（授業の画面で変えられます）';
                        cell.append(label, names);
                        return;
                    }
                    const select = document.createElement('select');
                    select.name = `subject_rooms[${id}][${info.day}]`;
                    select.dataset.day = info.day;
                    select.setAttribute('aria-label', `${subjects.find((s) => s.id === id)?.name ?? ''} ${info.label}曜の教室`);
                    select.append(new Option('指定なし', ''), ...info.rooms.map((room) => new Option(room.name, room.id)));

                    const auto = autoRoom(info);
                    const key = `${id}-${info.day}`;
                    // 保存してあった教室が自動の教室と同じなら、「自動」に戻す（クラスを選び直したときに、一緒に変わるように）
                    if (!settled.has(key) && Object.hasOwn(saved, info.day) && saved[info.day] !== '' && Number(saved[info.day]) === auto) {
                        delete saved[info.day];
                    }
                    settled.add(key);

                    const value = Object.hasOwn(saved, info.day) ? saved[info.day] : auto;
                    select.value = value === null ? '' : String(value);
                    // 選んであった教室が、授業の時間割から消えていたら、自動の教室を見せる
                    if (select.selectedIndex < 0) select.value = auto === null ? '' : String(auto);
                    select.disabled = !tr.querySelector('input[type="checkbox"]').checked; // 受講しない授業の教室は送らない
                    cell.append(label, select);
                });
                if (days.length === 0) cell.append('－'); // 曜日が決まっていない授業（不定期）
                td.append(cell);
                tr.append(td);
            }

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
                box.setAttribute('aria-label', `${subject.name}を${verb}する`);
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
                renderRooms(tr);
                return tr;
            }

            // 表に追加する（チェックを外して残っている行なら、チェックを付け直す）
            function add(id) {
                const subject = subjects.find((s) => s.id === id);
                if (!subject) return;

                const row = rowOf(id);
                if (row) {
                    row.querySelector('input[type="checkbox"]').checked = true;
                    row.querySelectorAll('.room-cell select').forEach((select) => { select.disabled = false; });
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
                    e.preventDefault(); // Enter でフォームが送信されないようにする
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

            if (withRooms) {
                // 表の中：チェックを付けた・外した（受講しない授業の教室は送らない）、教室を選んだ（手で選んだ教室として覚える）
                rows.addEventListener('change', (e) => {
                    const tr = e.target.closest('tr[data-id]');
                    if (!tr) return;
                    if (e.target.matches('input[type="checkbox"]')) {
                        tr.querySelectorAll('.room-cell select').forEach((select) => { select.disabled = !e.target.checked; });
                    } else if (e.target.matches('.room-cell select')) {
                        const id = Number(tr.dataset.id);
                        const saved = chosenRooms.get(id) ?? {};
                        saved[e.target.dataset.day] = e.target.value === '' ? '' : Number(e.target.value);
                        chosenRooms.set(id, saved);
                    }
                });
                // クラスを選び直したら、自動の教室を入れ直す（手で選んだ教室は、そのまま）
                classSelect?.addEventListener('change', () => rows.querySelectorAll('tr[data-id]').forEach(renderRooms));
                // 最初の表示（Blade で並べた行に、教室のマスを足す）
                rows.querySelectorAll('tr[data-id]').forEach(renderRooms);

                // 画面を開いたときに出していた教室を、subjects_before にも入れる（まだ保存していない「自動」の教室は、ここで決まるため）
                //   入れておかないと、この画面で変えていない自動の教室を「変えた」とみなして、ほかの画面で選んだ教室を上書きしてしまう
                const beforeInput = document.getElementById('subjects-before');
                if (beforeInput) {
                    const before = JSON.parse(beforeInput.value);
                    rows.querySelectorAll('.room-cell select').forEach((select) => {
                        const id = Number(select.closest('tr').dataset.id);
                        if (!before.ids.includes(id)) return; // この画面で足した授業（入力エラーで戻ってきたとき）
                        (before.rooms[id] ??= {})[select.dataset.day] ??= select.value;
                    });
                    beforeInput.value = JSON.stringify(before);
                }
            }
        });
    </script>
@endPushOnce