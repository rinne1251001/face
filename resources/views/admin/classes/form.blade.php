@extends('layouts.app')
@section('title', ($schoolClass->exists ? 'クラスの編集' : 'クラスの追加').'（'.$year->label.'）')

@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $schoolClass->exists ? 'クラスの編集' : 'クラスの追加' }}（{{ $year->label }}）</h1>
        </div>

        @include('admin.partials.year-lock-notice', ['year' => $year])

        <form class="form" method="POST" action="{{ $schoolClass->exists ? route('admin.classes.update', $schoolClass) : route('admin.classes.store') }}">
            @csrf
            @if ($schoolClass->exists)
                @method('PUT')
            @else
                {{-- どの年度にクラスを作るか（編集のときは、クラスの年度のまま） --}}
                <input type="hidden" name="year" value="{{ $year->year }}">
            @endif

            {{-- 読み取り専用の年度では、入力欄をまとめて押せなくする（担任・受講する授業の検索欄・×ボタン・チェックも押せなくなる） --}}
            <fieldset class="form-grid" @disabled(! $year->isEditable()) style="border: none; margin: 0; padding: 0;">
                <div>
                    <div class="input">
                        <label for="name">クラス名</label>
                        <input id="name" name="name" value="{{ old('name', $schoolClass->name) }}" placeholder="例：1T1" required>
                    </div>
                    @error('name')
                        <p class="input-error">{{ $message }}</p>
                    @enderror
                    @error('year')
                        <p class="input-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <div class="input">
                        <label for="grade">学年</label>
                        <select class="selectbox" id="grade" name="grade" required>
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}" @selected((int) old('grade', $schoolClass->grade) === $g)>{{ $g }}年</option>
                            @endfor
                        </select>
                    </div>
                    @error('grade')
                        <p class="input-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <div class="input">
                        <label for="classroom_id">ホームルームの教室</label>
                        <select class="selectbox" id="classroom_id" name="classroom_id">
                            <option value="">未設定</option>
                            @foreach ($classrooms as $classroom)
                                <option value="{{ $classroom->id }}" @selected(old('classroom_id', $schoolClass->classroom_id) == $classroom->id)>
                                    {{ $classroom->name }}（{{ $classroom->floor_label }}）
                                </option>
                            @endforeach
                        </select>
                        {{-- select の中には option しか置けないので、注意書きは外に出す --}}
                        @if ($classrooms->isEmpty())
                            <small>教室がまだ登録されていません。</small>
                        @endif
                    </div>
                    @error('classroom_id')
                        <p class="input-error">{{ $message }}</p>
                    @enderror
                </div>

                {{-- 担任（何人でも・なしでも可）。教師の画面の「受け持ちクラス」と同じ設定 --}}
                {{-- 検索して選ぶと、下の一覧に追加される（授業の編集画面の「担当教師」と同じ動き） --}}
                <div>
                    <div class="input">
                        <label for="teacher-search">担当教師<span style="font-size: 0.9em;">（名前・ログインIDで検索して選ぶ。何人でも追加できます）</span></label>
                        <div class="input-search">
                            {{-- name を付けないので、検索の文字そのものは送信されない --}}
                            <input type="search" id="teacher-search" placeholder="名前・ログインIDで検索" autocomplete="off"
                                role="combobox" aria-controls="teacher-results" aria-expanded="false" aria-autocomplete="list">
                            <ul id="teacher-results" role="listbox" aria-label="検索結果"></ul>
                        </div>

                        {{-- 選んだ教師。中の hidden の teacher_ids[] が送信される（1人も選ばなければ、担任なしで保存される） --}}
                        <div class="chip-list" id="teacher-chips">
                            @foreach ($selectedTeachers as $teacher)
                                <span class="chip" data-id="{{ $teacher->id }}">
                                    <input type="hidden" name="teacher_ids[]" value="{{ $teacher->id }}">
                                    {{ $teacher->name }} 先生
                                    <button type="button" class="chip-remove" aria-label="{{ $teacher->name }} 先生を外す">×</button>
                                </span>
                            @endforeach
                        </div>
                    </div>
                    @foreach (collect($errors->get('teacher_ids'))->merge($errors->get('teacher_ids.*'))->flatten()->unique() as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </div>

                {{-- 受講する授業（partials.subject-picker）。チェックを外して保存すると、その授業は外れる
                     授業の画面の「クラス」と同じ設定。追加した授業は、このクラスの生徒が受講生になる（保存は Roster\SyncClassSubjects）
                     教室の列 … 曜日ごとの、このクラスの教室（授業の時間割入力の「教室と担当教師」の、このクラスの行）。クラスごとに決めない授業は、授業の教室の名前だけ
                     表の列が多いので、2列の並びではなく、横幅いっぱいに出す（grid-column: 1 / -1） --}}
                <div style="grid-column: 1 / -1;">
                    @include('admin.partials.subject-picker', ['note' => 'チェックを外して保存すると外れます', 'withRooms' => true, 'roomsOfClass' => true])

                    @foreach (collect($errors->get('subject_ids'))->merge($errors->get('subject_ids.*'))->merge($errors->get('subjects_before'))->merge($errors->get('subject_rooms'))->merge($errors->get('subject_rooms.*'))->flatten()->unique() as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </div>
            </fieldset>

            @if ($year->isEditable())
                <button class="btn">保存</button>
            @endif
        </form>
    </div>
</main>
@endsection

@push('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 担任：名前・ログインIDで検索して選ぶ（授業の編集画面の「担当教師」と同じ動き）
        //   ・入力欄を選ぶと候補が開く（文字が空なら全員。追加済みの教師は出さない）
        //   ・全角・半角、大文字・小文字、空白、ひらがな・カタカナの違いは無視して探す
        //   ・候補を押す／↑↓で選んで Enter で、下の一覧に追加する（Enter でフォームは送信しない）
        //   ・×ボタンで外す（外した教師は、また候補に出る）
        document.addEventListener('DOMContentLoaded', () => {
            const search = document.getElementById('teacher-search');
            const results = document.getElementById('teacher-results');
            const selected = document.getElementById('teacher-chips'); // 選んだ教師を並べる場所
            if (!search || !results || !selected) return;

            const teachers = @json($teacherOptions); // [{ id, name, login_id, can_login }]
            let active = -1; // ↑↓キーで選んでいる候補の番号（-1 はどれも選んでいない）

            // 比べるための変換（全角・半角、大文字・小文字、空白、カタカナ → ひらがな をそろえる）
            const norm = (s) => String(s ?? '')
                .normalize('NFKC')
                .toLowerCase()
                .replace(/\s+/g, '')
                .replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60));

            const label = (t) => `${t.name} 先生`;
            const note = (t) => t.can_login ? t.login_id : `${t.login_id}・ログインできない設定`;
            const ids = () => [...selected.querySelectorAll('.chip')].map((chip) => Number(chip.dataset.id));
            const options = () => [...results.querySelectorAll('li[role="option"]')];

            // 候補の一覧を作り直す（追加済みの教師は出さない。文字が空なら全員）
            function renderResults() {
                const word = norm(search.value);
                const chosen = ids();
                const hits = teachers.filter((t) => !chosen.includes(t.id)
                    && [t.name, t.login_id].some((w) => norm(w).includes(word)));

                results.replaceChildren(...hits.map((t) => {
                    const li = document.createElement('li');
                    li.id = `teacher-option-${t.id}`;
                    li.setAttribute('role', 'option');
                    li.setAttribute('aria-selected', 'false');
                    li.dataset.id = t.id;
                    const main = document.createElement('span');
                    main.textContent = label(t); // textContent なので、名前に記号があっても安全
                    const small = document.createElement('span');
                    small.textContent = note(t);
                    li.append(main, small);
                    return li;
                }));

                if (hits.length === 0) {
                    const li = document.createElement('li');
                    li.className = 'empty';
                    li.textContent = teachers.length === 0 ? '教師がまだ登録されていません'
                        : chosen.length === teachers.length ? '全員追加済みです' : '見つかりません';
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

            // 下の一覧に追加する（Blade で並べたものと同じ形）
            function add(id) {
                const teacher = teachers.find((t) => t.id === id);
                if (!teacher || ids().includes(id)) return;

                const chip = document.createElement('span');
                chip.className = 'chip';
                chip.dataset.id = teacher.id;

                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'teacher_ids[]';
                hidden.value = teacher.id;

                const remove = document.createElement('button');
                remove.type = 'button'; // type="button" にしないと、押したときにフォームが送信される
                remove.className = 'chip-remove';
                remove.textContent = '×';
                remove.setAttribute('aria-label', `${label(teacher)}を外す`);

                chip.append(hidden, label(teacher), remove);
                selected.append(chip);
                search.value = '';
                // 追加したら候補の一覧を閉じる（開いたままだと、追加した教師の×ボタンが一覧に隠れて押せない）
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
                    e.preventDefault(); // Enter でクラスのフォームが送信されないようにする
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
            // 「見つかりません」などの文を押したときは止めない（フォーカスが外れて一覧が閉じ、下の欄を押せるようになる）
            results.addEventListener('mousedown', (e) => {
                if (e.target.closest('li[role="option"]')) e.preventDefault();
            });
            results.addEventListener('click', (e) => {
                const li = e.target.closest('li[role="option"]');
                if (li) add(Number(li.dataset.id));
            });

            // ×ボタンで外す（外した教師は、また候補に出る）
            //   押したボタンが消えるので、フォーカスは隣の教師の×ボタンへ移す（続けて外せるように）
            //   1人もいなくなったら入力欄へ（入力欄だと候補の一覧が開いて、ほかの×ボタンを隠してしまうため、最後だけ）
            selected.addEventListener('click', (e) => {
                const button = e.target.closest('.chip-remove');
                if (!button) return;
                const chip = button.closest('.chip');
                const neighbor = chip.nextElementSibling ?? chip.previousElementSibling;
                chip.remove();
                (neighbor?.querySelector('.chip-remove') ?? search).focus({ preventScroll: true });
            });
        });
    </script>
@endpush