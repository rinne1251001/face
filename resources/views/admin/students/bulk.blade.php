@extends('layouts.app')
@section('title', '生徒を一斉に追加（'.$year->label.'）')
@push('styles')
<style>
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
            名前と学籍番号が両方とも空の行は無視されます。1人でもエラーがあると、誰も登録されません。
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
                    @include('admin.students.partials.subject-picker', ['note' => 'チェックを付けた授業を、表の全員が受講します'])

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
        </form>
    </div>
</main>

@endsection

@push('scripts')
<script>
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