@extends('layouts.app')
@section('title', $teacher->exists ? '教師の編集' : '教師の追加')

@section('content')
@php
    // 受け持ちクラスの検索の候補（JS に渡す。学年順 → 名前順で、選んだクラスもこの順に並ぶ）
    $classOptions = $classes->map(fn ($schoolClass) => [
        'id' => $schoolClass->id,
        'name' => $schoolClass->name,
        'grade' => $schoolClass->grade,
    ])->values();
@endphp
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            {{-- 年度がまだ1つもないときは $year が null なので、年度は出さない --}}
            <h1 class="page-title">{{ $teacher->exists ? '教師の編集' : '教師の追加' }}@if ($year)（{{ $year->label }}）@endif</h1>
            <a class="btn" href="{{ route('admin.teachers.index', ['year' => $year?->year]) }}">教師一覧</a>
        </div>

        <form class="form" method="POST" action="{{ $teacher->exists ? route('admin.teachers.update', $teacher) : route('admin.teachers.store') }}">
            @csrf
            @if ($teacher->exists)
                @method('PUT')
            @endif
            {{-- どの年度の受け持ち・担当を保存するか --}}
            <input type="hidden" name="year" value="{{ $year?->year }}">

            <div class="form-grid">
                <div>
                    <div class="input">
                        <label for="name">名前</label>
                        <input name="name" id="name" value="{{ old('name', $teacher->name) }}" required>
                    </div>
                    @foreach ($errors->get('name') as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </div>

                <div>
                    <div class="input">
                        <label for="login_id">ログインID</label>
                        <input name="login_id" id="login_id"
                        value="{{ old('login_id', $teacher->login_id) }}"
                        pattern="[a-zA-Z0-9_-]+"
                        title="半角英数字、ハイフン(-)、アンダースコア(_)のみで入力してください"
                        maxlength="50"
                        required>
                    </div>
                    @foreach ($errors->get('login_id') as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </div>
            </div>

            <div class="form-grid">
                <div>
                    <div class="input">
                        <label for="password">パスワード（8文字以上）</label>
                        <input type="password" name="password" id="password" autocomplete="new-password" @required(! $teacher->exists)>
                    </div>
                    @foreach ($errors->get('password') as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </div>

                <div>
                    <div class="input">
                        <label for="password_confirmation">パスワード（確認のためもう一度）</label>
                        <input type="password" name="password_confirmation" id="password_confirmation" autocomplete="new-password" @required(! $teacher->exists)>
                    </div>
                    @foreach ($errors->get('password_confirmation') as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </div>
            </div>

            <div>
                <label class="checkbox">
                    <input type="checkbox" name="can_login" value="1" @checked(session()->hasOldInput() ? old('can_login') : $teacher->can_login)>
                    <svg><use href="#check" /></svg>
                    ログイン可
                </label>
                {{-- 年度が終わる前に年度更新をした、続けない教師（チェックを外して保存すると、すぐにログインできなくなる） --}}
                @if ($teacher->loginUntil() !== null)
                    <p class="muted">年度更新で続けない教師になったため、{{ $teacher->loginUntil()->format('Y/m/d') }}までログインできます（次の日から、ログインできなくなります）。取りやめるときは、いちどチェックを外して保存してから、もう一度チェックを付けて保存してください。</p>
                @endif
            </div>

            @if ($year === null)
                <p class="note">年度がまだ登録されていないため、受け持ちクラスと担当授業は設定できません。</p>
            @else
                @include('admin.partials.year-lock-notice', ['year' => $year])

                {{-- 読み取り専用の年度は、受け持ち・担当を変更できない
                     （fieldset の disabled で、中の検索欄・×ボタン・チェックボックスをまとめて押せなくする。中の値も送信されない） --}}
                <fieldset class="form" @disabled(! $year->isEditable()) style="border: none; margin: 0; padding: 0;">

                    {{-- 受け持ちクラス：クラス名・学年で検索して選ぶ（クラスの編集画面の「担当教師」と同じ動き）
                         選んだクラスは下に並び、中の hidden の class_ids[] が送信される（1つも選ばなければ、受け持ちなしで保存される） --}}
                    <div>
                        <div class="input">
                            <label for="class-search">受け持ちクラス（{{ $year->label }}・なしでも可）</label>
                            <div class="input-search">
                                {{-- name を付けないので、検索の文字そのものは送信されない --}}
                                <input type="search" id="class-search" placeholder="クラス名・学年で検索" autocomplete="off"
                                    role="combobox" aria-controls="class-results" aria-expanded="false" aria-autocomplete="list">
                                <ul id="class-results" role="listbox" aria-label="検索結果"></ul>
                            </div>
                            <div class="chip-list" id="class-chips">
                                @foreach ($classes->whereIn('id', $selectedClassIds) as $schoolClass)
                                    <span class="chip" data-id="{{ $schoolClass->id }}">
                                        <input type="hidden" name="class_ids[]" value="{{ $schoolClass->id }}">
                                        {{ $schoolClass->name }}（{{ $schoolClass->grade }}年）
                                        <button type="button" class="chip-remove" aria-label="{{ $schoolClass->name }}を外す">×</button>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                        @foreach (collect($errors->get('class_ids'))->merge($errors->get('class_ids.*'))->flatten() as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    {{-- 担当授業：授業名・曜日・学年で検索して選ぶと、表に追加される（生徒の「受講する授業」と同じ部品）
                         表のチェックが付いている授業だけが subject_ids[] で送信される。チェックを外して保存すると、担当から外れる --}}
                    <div>
                        @include('admin.partials.subject-picker', [
                            'label' => "担当授業（{$year->label}・なしでも可）",
                            'verb' => '担当',
                            'note' => 'チェックを外して保存すると外れます',
                        ])
                        @foreach (collect($errors->get('subject_ids'))->merge($errors->get('subject_ids.*'))->flatten() as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>
                </fieldset>
            @endif

            <button class="btn">保存</button>
        </form>
    </div>
</main>
@endsection

@push('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 受け持ちクラス：クラス名・学年で検索して選ぶ（クラスの編集画面の「担当教師」と同じ動き）
        //   ・入力欄を選ぶと候補が開く（文字が空なら全部。追加済みのクラスは出さない）
        //   ・全角・半角、大文字・小文字、空白、ひらがな・カタカナの違いは無視して探す
        //   ・候補を押す／↑↓で選んで Enter で、下の一覧に追加する（Enter でフォームは送信しない）
        //   ・×ボタンで外す（外したクラスは、また候補に出る）
        document.addEventListener('DOMContentLoaded', () => {
            const search = document.getElementById('class-search');
            const results = document.getElementById('class-results');
            const selected = document.getElementById('class-chips'); // 選んだクラスを並べる場所
            if (!search || !results || !selected) return; // 年度がないときは、欄そのものがない

            const classes = @json($classOptions); // [{ id, name, grade }]（学年順 → 名前順）
            const order = new Map(classes.map((c, i) => [c.id, i])); // 選んだクラスを、この順に並べるための番号
            let active = -1; // ↑↓キーで選んでいる候補の番号（-1 はどれも選んでいない）

            // 比べるための変換（全角・半角、大文字・小文字、空白、カタカナ → ひらがな をそろえる）
            const norm = (s) => String(s ?? '')
                .normalize('NFKC')
                .toLowerCase()
                .replace(/\s+/g, '')
                .replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60));

            const label = (c) => `${c.name}（${c.grade}年）`;
            const ids = () => [...selected.querySelectorAll('.chip')].map((chip) => Number(chip.dataset.id));
            const options = () => [...results.querySelectorAll('li[role="option"]')];

            // 候補の一覧を作り直す（追加済みのクラスは出さない。文字が空なら全部）
            function renderResults() {
                const word = norm(search.value);
                const chosen = ids();
                const hits = classes.filter((c) => !chosen.includes(c.id)
                    && [c.name, `${c.grade}年`].some((w) => norm(w).includes(word)));

                results.replaceChildren(...hits.map((c) => {
                    const li = document.createElement('li');
                    li.id = `class-option-${c.id}`;
                    li.setAttribute('role', 'option');
                    li.setAttribute('aria-selected', 'false');
                    li.dataset.id = c.id;
                    const main = document.createElement('span');
                    main.textContent = c.name; // textContent なので、クラス名に記号があっても安全
                    const small = document.createElement('span');
                    small.textContent = `${c.grade}年`;
                    li.append(main, small);
                    return li;
                }));

                if (hits.length === 0) {
                    const li = document.createElement('li');
                    li.className = 'empty';
                    li.textContent = classes.length === 0 ? 'クラスがまだ登録されていません'
                        : chosen.length === classes.length ? 'すべて追加済みです' : '見つかりません';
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

            // 下の一覧に追加する（Blade で並べたものと同じ形。学年順 → 名前順になる位置に入れる）
            function add(id) {
                const schoolClass = classes.find((c) => c.id === id);
                if (!schoolClass || ids().includes(id)) return;

                const chip = document.createElement('span');
                chip.className = 'chip';
                chip.dataset.id = schoolClass.id;

                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'class_ids[]';
                hidden.value = schoolClass.id;

                const remove = document.createElement('button');
                remove.type = 'button'; // type="button" にしないと、押したときにフォームが送信される
                remove.className = 'chip-remove';
                remove.textContent = '×';
                remove.setAttribute('aria-label', `${schoolClass.name}を外す`);

                chip.append(hidden, label(schoolClass), remove);
                const next = [...selected.querySelectorAll('.chip')]
                    .find((other) => order.get(Number(other.dataset.id)) > order.get(id));
                selected.insertBefore(chip, next ?? null); // 後ろのクラスがなければ、いちばん後ろ
                search.value = '';
                // 追加したら候補の一覧を閉じる（開いたままだと、追加したクラスの×ボタンが一覧に隠れて押せない）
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
                    e.preventDefault(); // Enter で教師のフォームが送信されないようにする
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

            // ×ボタンで外す（外したクラスは、また候補に出る）
            //   押したボタンが消えるので、フォーカスは隣のクラスの×ボタンへ移す（続けて外せるように）
            //   1つもなくなったら入力欄へ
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