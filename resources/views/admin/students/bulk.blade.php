@extends('layouts.app')
@section('title', '生徒を一斉に追加（'.$year->label.'）')
@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
    .no-border td:first-child,
    .no-border td:last-child {
        text-align: center;
        vertical-align: middle;
    }
    .remove-row {
        color: var(--color-accent);
        font-weight: bold;
    }
    .add-row {
        color: var(--color-main);
        font-weight: bold;
    }

    /* フィルハンドル（Excel のように、選んでいるマスの右下の四角を下へ引っ張ると、下の行に続きの値が入る。下の JS） */
    #rows td { position: relative; }
    /* 選んでいるマス（入力欄は枠なしなので、内側に線を引いて Excel の太枠のかわりにする） */
    #rows td:focus-within :is(input, select) { box-shadow: inset 0 0 0 2px var(--color-main); }
    .fill-handle {
        position: absolute;
        right: -4px;
        bottom: -4px;
        z-index: 2; /* 右と下のマスの入力欄より上に出す */
        width: 8px;
        height: 8px;
        background-color: var(--color-main);
        border: 1px solid var(--color-bg);
        cursor: crosshair;
        touch-action: none; /* タッチで引っ張ったときに、画面がスクロールしないように */
    }
    /* 引っ張っているあいだ、値が入るマス */
    #rows td.fill-target :is(input, select) { background-color: var(--color-sub); }
</style>
@endpush
@section('content')

<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>生徒を一斉に追加</h1>
        </div>

        @include('admin.partials.year-lock-notice', ['year' => $year])

        @if ($departments->isEmpty())
            <p>学科が登録されていません。先に学科を登録してください。</p>
        @endif

        <p class="note mb-4">
            Excel で「名前・フリガナ・学籍番号・出席番号・クラス名」の順に並んだ範囲をコピーし、表の「名前」のマスを選んで Ctrl+V で貼り付けると一気に入力できます。<br>
            クラスと出席番号は、決まっていなければ空欄（未定）のままで登録できます。あとで生徒ごとに設定してください。<br>
            名前と学籍番号が両方とも空の行は無視されます。1人でもエラーがあると、誰も登録されません。<br>
            マスを選んで右下の四角を下へ引っ張ると、Excel と同じように下の行に続きの番号が入ります（数字で終わらない値とクラスは、同じ値が入ります）。
        </p>

        @if ($errors->any())
            <ul class="error">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif

        @php
            // エラーで戻ってきたときは入力していた行を、最初は空の行を10行出す
            $rows = old('students') ?: array_fill(0, 10, []);
        @endphp

        <form class="form" method="POST" action="{{ route('admin.students.bulk.store') }}">
            @csrf

            {{-- どの年度に登録するか --}}
            <input type="hidden" name="year" value="{{ $year->year }}">

            <div class="table-container no-border">
                <table>
                    <thead>
                        <tr>
                            <th></th>
                            <th>名前</th>
                            <th>フリガナ</th>
                            <th>学籍番号</th>
                            <th>出席番号</th>
                            <th>クラス</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="rows">
                        @foreach ($rows as $i => $row)
                            <tr>
                                <td class="row-no">{{ $loop->iteration }}</td>
                                <td>
                                    <input name="students[{{ $i }}][name]" value="{{ $row['name'] ?? '' }}" maxlength="100"
                                        @class(['invalid' => $errors->has("students.$i.name")])>
                                </td>
                                <td>
                                    <input name="students[{{ $i }}][furigana]" value="{{ $row['furigana'] ?? '' }}" maxlength="300"
                                        @class(['invalid' => $errors->has("students.$i.furigana")])>
                                </td>
                                <td>
                                    <input name="students[{{ $i }}][student_number]" value="{{ $row['student_number'] ?? '' }}" maxlength="20"
                                        @class(['invalid' => $errors->has("students.$i.student_number")])>
                                </td>
                                <td>
                                    <input name="students[{{ $i }}][attend_number]" value="{{ $row['attend_number'] ?? '' }}" maxlength="20"
                                        @class(['invalid' => $errors->has("students.$i.attend_number")])>
                                </td>
                                <td>
                                    <select name="students[{{ $i }}][school_class_id]"
                                            @class(['invalid' => $errors->has("students.$i.school_class_id")])>
                                        <option value="">選択してください</option>
                                        @foreach ($classes as $class)
                                            <option value="{{ $class->id }}" @selected(($row['school_class_id'] ?? '') == $class->id)>{{ $class->name }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td><button type="button" class="remove-row" title="この行を削除">×</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                    {{-- 行を増やすボタンは tbody の外（tfoot）に置く。tbody#rows の行は、JS が全部「生徒の行」として扱うため
                         （中に置くと、行番号の振り直し・貼り付け・行数の上限で、ボタンの行まで生徒の行として数えてしまう） --}}
                    <tfoot>
                        <tr><td colspan="7"><button type="button" class="add-row" id="add-rows">＋ 10行追加</button></td></tr>
                    </tfoot>
                </table>
            </div>

            <div class="form" style="gap: 10px;">
                {{-- 学科と学年は、表の全員に共通（学科や学年が違う生徒は、分けて登録する） --}}
                <div class="form-grid">
                    <div class="input">
                        <label>学科（全員共通）</label>
                        <select class="selectbox" name="department_id" required @class(['invalid' => $errors->has('department_id')])>
                            <option value="">選択してください</option>
                            @foreach ($departments as $department)
                                <option value="{{ $department->id }}" @selected(old('department_id') == $department->id)>{{ $department->name }}（{{ $department->years }}年制）</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="input">
                        <label>学年（全員共通）</label>
                        <select class="selectbox" name="grade" required @class(['invalid' => $errors->has('grade')])>
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}" @selected((int) old('grade', 1) === $g)>{{ $g }}年</option>
                            @endfor
                        </select>
                    </div>
                </div>

                {{-- 選ぶと、すぐに表の全行のクラスに入る。あとから増やした行にも入る（name がないので送信はされない） --}}
                <div class="input">
                    <label for="bulk-class">クラスをまとめて設定（選ぶと全行に入ります）</label>
                    <select class="selectbox" id="bulk-class">
                        <option value="">選択してください</option>
                        @foreach ($classes as $class)
                            <option value="{{ $class->id }}">{{ $class->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    {{-- 受講する授業（partials.subject-picker）。チェックを付けた授業を、表の全員が受講する --}}
                    @include('admin.partials.subject-picker', ['note' => 'チェックを付けた授業を、表の全員が受講します'])

                    @foreach (collect($errors->get('subject_ids'))->merge($errors->get('subject_ids.*'))->flatten() as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </div>

                <div>
                    <label class="checkbox">
                        <input type="checkbox" name="is_active" value="1" @checked(session()->hasOldInput() ? old('is_active') : true)>
                        <svg><use href="#check" /></svg>
                        照合の対象にする
                    </label>
                </div>
            </div>

            <button class="btn">まとめて保存</button>

            {{-- 人数が多くても、うしろの項目（受講する授業・照合の対象）が欠けたまま保存されないように（フォームのいちばん最後に置く） --}}
            @include('admin.partials.form-end', ['tables' => ['students', 'subject_ids']])
        </form>
    </div>
</main>

@endsection

@push('scripts')
<script nonce="{{ Vite::cspNonce() }}">
(() => {
    const MAX_ROWS = 200;
    const COLS = ['name', 'furigana', 'student_number', 'attend_number', 'school_class_id']; // 貼り付けるときの列の順番
    const tbody = document.getElementById('rows');
    const bulkClass = document.getElementById('bulk-class'); // クラスをまとめて設定

    // name="students[3][name]" → "name"
    const fieldOf = (el) => el.name.match(/\[(\w+)\]$/)[1];
    const cellOf = (tr, field) => tr.querySelector(`[name$="[${field}]"]`);

    // 行番号と name の番号を上から 0, 1, 2… に振り直す
    function renumber() {
        [...tbody.rows].forEach((tr, i) => {
            tr.querySelector('.row-no').textContent = i + 1;
            tr.querySelectorAll('[name]').forEach((el) => {
                el.name = el.name.replace(/^students\[\d+\]/, `students[${i}]`);
            });
        });
    }

    // 空の行を1行増やして、その行を返す（1行目をコピーして中身を消す）
    function addRow() {
        if (tbody.rows.length >= MAX_ROWS) return null;
        const tr = tbody.rows[0].cloneNode(true);
        // 1行目にフィルハンドル（右下の四角）や、引っ張っているあいだの色があれば、コピーには入れない
        tr.querySelectorAll('.fill-handle').forEach((el) => el.remove());
        tr.querySelectorAll('.fill-target').forEach((td) => td.classList.remove('fill-target'));
        tr.querySelectorAll('input, select').forEach((el) => {
            el.value = '';
            el.classList.remove('invalid');
        });
        // クラスをまとめて設定していれば、増やした行にもそのクラスを入れる（貼り付けにクラスの列があれば、そちらで上書きされる）
        cellOf(tr, 'school_class_id').value = bulkClass.value;
        tbody.appendChild(tr);
        renumber();
        return tr;
    }

    // クラス名の文字からクラスを選ぶ（全角・半角や空白の違いは無視）
    const norm = (s) => s.normalize('NFKC').replace(/\s+/g, '').toLowerCase();
    function setClass(select, text) {
        // 「未定」と書いてあれば、未定（空）にする
        const option = norm(text) === norm('未定')
            ? select.options[0]
            : [...select.options].find((o) => o.value && norm(o.text) === norm(text));
        select.value = option ? option.value : '';
        select.classList.toggle('invalid', !option && text.trim() !== ''); // 見つからないクラス名は赤くする
    }

    // Excel からの貼り付け（行はタブ区切り、行と行は改行区切り）
    tbody.addEventListener('paste', (e) => {
        if (!e.target.matches('input, select')) return;
        const text = e.clipboardData.getData('text');
        const lines = text.replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n');
        if (lines.length === 1 && !lines[0].includes('\t')) return; // 1マスだけならふつうに貼り付け
        e.preventDefault();

        if (/名前|学籍番号/.test(lines[0])) lines.shift(); // 見出しの行もコピーしていたら飛ばす

        const startRow = e.target.closest('tr').sectionRowIndex;
        const startCol = COLS.indexOf(fieldOf(e.target));
        let overflow = 0;

        lines.forEach((line, r) => {
            const tr = tbody.rows[startRow + r] || addRow();
            if (!tr) { overflow++; return; }
            line.split('\t').forEach((value, c) => {
                const field = COLS[startCol + c];
                if (!field) return; // 表より右の列は無視
                const el = cellOf(tr, field);
                if (field === 'school_class_id') {
                    setClass(el, value);
                } else {
                    el.value = value.trim();
                    el.classList.remove('invalid');
                }
            });
        });

        if (overflow) alert(`一度に追加できるのは${MAX_ROWS}行までです。${overflow}行は貼り付けられませんでした。`);
    });

    // Enter・↓ で下の行、↑ で上の行へ（Enter で送信されないようにする）
    tbody.addEventListener('keydown', (e) => {
        if (!['Enter', 'ArrowDown', 'ArrowUp'].includes(e.key)) return;
        if (e.isComposing || e.keyCode === 229) return; // 日本語入力の変換中は何もしない
        if (e.target.tagName === 'SELECT' && e.key !== 'Enter') return; // セレクトの↑↓は選択肢の切り替えに使う
        e.preventDefault();
        const tr = e.target.closest('tr');
        const next = e.key === 'ArrowUp'
            ? tr.previousElementSibling
            : tr.nextElementSibling || (e.key === 'Enter' ? addRow() : null);
        next && cellOf(next, fieldOf(e.target)).focus();
    });

    // 行の削除（最後の1行は消さずに中身だけ消す）
    tbody.addEventListener('click', (e) => {
        if (!e.target.closest('.remove-row')) return;
        const tr = e.target.closest('tr');
        if (tbody.rows.length === 1) {
            tr.querySelectorAll('input, select').forEach((el) => { el.value = ''; });
        } else {
            tr.remove();
            renumber();
        }
    });

    document.getElementById('add-rows').addEventListener('click', () => {
        for (let i = 0; i < 10; i++) addRow();
    });

    // ---- フィルハンドル（Excel のように、選んでいるマスの右下の四角を下へ引っ張ると、下の行に続きの値が入る） ----
    //   ・数字で終わる値は 1 ずつ増やす（学籍番号 2630012 → 2630013、出席番号 9 → 10。先頭の 0 の桁数はそのまま：0099 → 0100）
    //   ・数字で終わらない値（名前・フリガナ）と、クラスは、同じ値を入れる
    //   ・空のマスからは引っ張れない（下の行を、うっかり空にしないように）
    //   ・表のいちばん下より下へ引っ張ると、行を増やしながら入れる（MAX_ROWS まで）
    //   ・引っ張っている途中で Esc を押すと、やめる（何も入れない）
    const handle = document.createElement('span');
    handle.className = 'fill-handle';
    handle.title = '下へ引っ張ると、下の行に続きの値が入ります';
    handle.setAttribute('aria-hidden', 'true'); // マウス・タッチ用（キーボードでは、Excel からの貼り付けで入れる）
    let fill = null; // 引っ張っているあいだ：{ field, value, isSelect, start（元のマスの行の番号）, end（どの行まで入れるか） }

    // n 個先の値（'2630012' → '2630013'、'0099' → '0100'、'A-9' → 'A-10'。数字で終わらなければ、そのまま）
    // 長い学籍番号でも桁あふれしないように BigInt で足す
    function nth(value, n) {
        const match = value.match(/^(.*?)(\d+)$/);
        if (!match) return value;
        const [, prefix, digits] = match;
        return prefix + (BigInt(digits) + BigInt(n)).toString().padStart(digits.length, '0');
    }

    // 値が入るマスに色を付ける（元のマスの次の行から end の行まで）
    function markFill() {
        [...tbody.rows].forEach((tr, i) => {
            cellOf(tr, fill.field).closest('td').classList.toggle('fill-target', i > fill.start && i <= fill.end);
        });
    }

    // 引っ張り終わったら値を入れる（apply が false なら入れずにやめる）
    function finishFill(apply) {
        if (!fill) return;
        if (apply) {
            for (let i = fill.start + 1; i <= fill.end; i++) {
                const el = cellOf(tbody.rows[i], fill.field);
                el.value = fill.isSelect ? fill.value : nth(fill.value, i - fill.start); // クラス（select の値はID）は増やさない
                el.classList.remove('invalid');
            }
        }
        tbody.querySelectorAll('.fill-target').forEach((td) => td.classList.remove('fill-target'));
        fill = null;
    }

    // マスを選んだら、そのマスの右下に四角を出す（表の外を選んだら消す）
    tbody.addEventListener('focusin', (e) => {
        if (!e.target.matches('input, select')) return;
        e.target.closest('td').append(handle);
        // 表が画面より横に長いと、右の端のマスの四角が、表の枠の外に隠れることがある。見えるところまで少しだけスクロールする
        handle.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    });
    tbody.addEventListener('focusout', (e) => {
        if (!fill && !tbody.contains(e.relatedTarget)) handle.remove();
    });

    handle.addEventListener('pointerdown', (e) => {
        const td = handle.parentElement;
        const el = td?.querySelector('input, select');
        if (!el || el.value === '') return; // 空のマスからは引っ張れない
        e.preventDefault(); // 選んでいるマスから、フォーカスが外れないようにする
        handle.setPointerCapture(e.pointerId); // 四角の外へ動かしても、ここに pointermove が届くようにする
        const start = td.closest('tr').sectionRowIndex;
        fill = { field: fieldOf(el), value: el.value, isSelect: el.tagName === 'SELECT', start, end: start };
    });
    handle.addEventListener('mousedown', (e) => e.preventDefault()); // 念のため（フォーカスを動かさない）

    handle.addEventListener('pointermove', (e) => {
        if (!fill) return;
        // 画面の下の端まで来たら、少しずつスクロールする
        if (e.clientY > window.innerHeight - 40) window.scrollBy(0, 20);
        // 表のいちばん下の行より下へ引っ張ったら、1行増やす（MAX_ROWS までは addRow() が止める）
        if (e.clientY > tbody.rows[tbody.rows.length - 1].getBoundingClientRect().bottom) addRow();
        // 指している行（元のマスより上なら、何も入れない）
        let end = fill.start;
        [...tbody.rows].forEach((tr, i) => {
            if (i > fill.start && tr.getBoundingClientRect().top <= e.clientY) end = i;
        });
        fill.end = end;
        markFill();
    });
    handle.addEventListener('pointerup', () => finishFill(true));
    handle.addEventListener('pointercancel', () => finishFill(false));
    document.addEventListener('keydown', (e) => {
        if (fill && e.key === 'Escape') finishFill(false);
    });

    // クラスをまとめて設定：選んだら、すぐに表の全行のクラスに入れる（行ごとに選んであったクラスも上書きする）
    //   「選択してください」に戻したときは何もしない（行ごとに選んだクラスを、うっかり全部消さないように）
    bulkClass.addEventListener('change', () => {
        if (bulkClass.value === '') return;
        tbody.querySelectorAll('select').forEach((s) => {
            s.value = bulkClass.value;
            s.classList.remove('invalid');
        });
    });
})();
</script>
@endpush