@extends('layouts.app')
@section('title', ($student->exists ? '生徒の編集' : '生徒の追加').'（'.$year->label.'）')
@push('styles')
<style>
:root {
    --color-danger: #ef4444;
}

/* レイアウト・カード */
.page-title { font-size: 24px; font-weight: bold; margin: 0; }
.btn-back { color: var(--color-accent); text-decoration: none; font-size: 14px; }
.btn-back:hover { color: var(--color-font); }
.form-card { background: var(--color-bg); border: 1px solid var(--color-font-light); border-radius: 8px; padding: 28px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }

/* フォームパーツ（入力欄は共通の .input。ここでは並べ方と、.input にないものだけ） */
.form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
/* 顔写真の見出し（入力欄ではないので .input の外） */
.form-label { display: block; font-size: 14px; font-weight: 600; color: var(--color-main); margin-bottom: 6px; }
.required-badge { color: var(--color-danger); font-size: 12px; margin-left: 4px; }
/* 選択欄（.input は select の見た目を決めていないので、.input の入力欄と同じ見た目にする） */
.input > select { min-width: 0; background-color: color-mix(in srgb, var(--color-font-light), transparent 80%); border: none; outline: none; padding: 7px 10px; font-size: 1.05em; }
/* チェックボックスには、.input の入力欄の見た目（背景・余白）を付けない */
.input input[type="checkbox"] { padding: 0; background: none; }

/* チェックボックス・カード */
.checkbox-card { background: var(--color-sub); border: 1px solid var(--color-font-light); border-radius: 6px; padding: 14px; }
.checkbox-item { display: flex; align-items: center; gap: 8px; font-size: 14px; cursor: pointer; margin-bottom: 8px; }
.checkbox-item:last-child { margin-bottom: 0; }
.checkbox-item input[type="checkbox"] { width: 16px; height: 16px; accent-color: var(--color-main); cursor: pointer; }
.input .checkbox-item { font-size: 14px; padding-left: 0; } /* .input の中でも、授業の一覧の文字はそのままの大きさ */

/* ボタン */
.form-actions { display: flex; justify-content: flex-end; gap: 12px; margin-top: 28px; padding-top: 20px; border-top: 1px solid var(--color-font-light); }
.btn-primary, .btn-secondary { padding: 10px 18px; border-radius: 6px; font-size: 14px; font-weight: bold; cursor: pointer; }
.btn-primary { background: var(--color-main); color: var(--color-bg); border: none; }
.btn-primary:hover { background: var(--color-accent); }
.btn-secondary { background: var(--color-bg); color: var(--color-main); border: 1px solid var(--color-font-light); }
.btn-secondary:hover { background: var(--color-sub); }

.delete:hover {
    color: var(--color-accent);
}
/* 読み取り専用の年度では、入力欄をまとめて押せなくする（fieldset の disabled）。欄と欄のあいだは 20px */
.form-fieldset { display: grid; gap: 20px; border: none; margin: 0; padding: 0; min-width: 0; }
.optional-note { color: var(--color-font-light); font-size: 12px; margin-left: 4px; font-weight: normal; }
</style>
@endpush

@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $student->exists ? '生徒の編集' : '生徒の追加' }}（{{ $year->label }}）</h1>
            <a href="{{ route('admin.students.index', ['year' => $year->year]) }}" class="btn-back">← 一覧に戻る</a>
        </div>

        @include('admin.partials.year-lock-notice', ['year' => $year])

        @php
            $editable = $year->isEditable(); // false なら見るだけ（入力欄も保存ボタンも使えない）
        @endphp

        <div class="form-card">
            {{-- メインフォーム（登録・更新用） --}}
            <form id="student-form" method="POST" action="{{ $student->exists ? route('admin.students.update', $student) : route('admin.students.store') }}">
                @csrf
                @if ($student->exists)
                    @method('PUT')
                @endif
                {{-- どの年度の在籍・授業を保存するか --}}
                <input type="hidden" name="year" value="{{ $year->year }}">

                <fieldset class="form-fieldset" @disabled(! $editable)>
                    <div class="form-grid">
                        <div>
                            <div class="input">
                                <label for="name">名前 <span class="required-badge">*</span></label>
                                <input id="name" name="name" value="{{ old('name', $student->name) }}" type="text" placeholder="例: 山田太郎" required>
                            </div>
                            @foreach ($errors->get('name') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="furigana">フリガナ <span class="required-badge">*</span></label>
                                <input id="furigana" name="furigana" value="{{ old('furigana', $student->furigana) }}" type="text" placeholder="例: ヤマダタロウ" required>
                            </div>
                            @foreach ($errors->get('furigana') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="student_number">学籍番号 <span class="required-badge">*</span></label>
                                <input id="student_number" name="student_number" value="{{ old('student_number', $student->student_number) }}" type="text" placeholder="例: 0000000" required>
                            </div>
                            @foreach ($errors->get('student_number') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                    </div>

                    {{-- ここから下は、この年度だけの内容（年度が変わると、別の値になる） --}}
                    <div class="form-grid">
                        {{-- 何年で卒業するかは学科で決まる。転科したら、転科した年度の学科を変える（前の年度の学科はそのまま残る） --}}
                        <div>
                            <div class="input">
                                <label for="department_id">学科 <span class="required-badge">*</span> <span class="optional-note">{{ $year->label }}の学科</span></label>
                                <select id="department_id" name="department_id" required>
                                    <option value="">選択してください</option>
                                    @foreach ($departments as $department)
                                        <option value="{{ $department->id }}" @selected(old('department_id', $enrollment->department_id) == $department->id)>
                                            {{ $department->name }}（{{ $department->years }}年制）
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            @foreach ($errors->get('department_id') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="grade">学年 <span class="required-badge">*</span></label>
                                <select id="grade" name="grade" required>
                                    @for ($g = 1; $g <= $maxGrade; $g++)
                                        <option value="{{ $g }}" @selected((int) old('grade', $enrollment->grade) === $g)>{{ $g }}年</option>
                                    @endfor
                                </select>
                            </div>
                            @foreach ($errors->get('grade') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="school_class_id">クラス <span class="optional-note">決まっていなければ「未定」</span></label>
                                <select id="school_class_id" name="school_class_id">
                                    <option value="">未定</option>
                                    @foreach ($classes as $schoolClass)
                                        <option value="{{ $schoolClass->id }}" @selected(old('school_class_id', $enrollment->school_class_id) == $schoolClass->id)>
                                            {{ $schoolClass->name }}（{{ $schoolClass->grade }}年）
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            @foreach ($errors->get('school_class_id') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="attend_number">出席番号 <span class="optional-note">クラスが決まってから入力</span></label>
                                <input id="attend_number" name="attend_number" value="{{ old('attend_number', $enrollment->attend_number) }}" type="text" placeholder="例: 14">
                            </div>
                            @foreach ($errors->get('attend_number') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                    </div>

                    <div>
                        <div class="input">
                            <label>受講する授業（{{ $year->label }}・未定なら空のまま）</label>
                            <div class="checkbox-card">
                                @forelse ($subjects as $subject)
                                    <label class="checkbox-item">
                                        <input type="checkbox" name="subject_ids[]" value="{{ $subject->id }}"
                                            @checked(in_array($subject->id, $selectedSubjectIds, true))>
                                        {{ $subject->name }}（{{ $subject->schedule_label }}）
                                    </label>
                                @empty
                                    <p>{{ $year->label }}の授業が登録されていません。</p>
                                @endforelse
                            </div>
                        </div>
                        @foreach (collect($errors->get('subject_ids'))->merge($errors->get('subject_ids.*'))->flatten() as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <label class="checkbox-item">
                            <input type="checkbox" name="is_active" value="1" @checked(session()->hasOldInput() ? old('is_active') : $student->is_active)>
                            <span style="font-weight: 600;">照合の対象にする</span>
                        </label>
                    </div>
                </fieldset>

                {{-- 入力エラーは、それぞれの欄の下に出す。どの欄のものでもないエラーがあれば、ここに出す --}}
                @foreach (collect($errors->getMessages())->reject(fn ($messages, $key) => in_array(\Illuminate\Support\Str::before($key, '.'), ['name', 'furigana', 'student_number', 'department_id', 'grade', 'school_class_id', 'attend_number', 'subject_ids'], true))->flatten() as $message)
                    <p class="input-error">{{ $message }}</p>
                @endforeach

                {{-- 顔写真は年度に関係ないので、読み取り専用の年度でも登録・削除できる --}}
                @if ($student->exists)
                    <label class="form-label">登録済みの顔写真（{{ $student->faceSamples->count() }}枚）</label>
                    <div><a class="btn-secondary" href="{{ route('admin.faces.create', $student) }}">カメラで顔写真を登録する</a></div>
                    <div class="thumbs">
                        @foreach ($student->faceSamples as $sample)
                            <figure style="display:inline-block; margin:0">
                                <img src="{{ route('admin.faces.image', $sample) }}" alt="">
                                {{-- form属性で外側のフォームと紐付け --}}
                                <button type="submit" form="delete-face-{{ $sample->id }}" class="delete" onclick="return confirm('この写真を削除しますか？')">削除</button>
                            </figure>
                        @endforeach
                    </div>
                @endif

                <div class="form-actions">
                    @if (! $editable)
                        <span>読み取り専用のため、変更できません。</span>
                    @elseif ($student->exists)
                        {{-- form属性で外側の削除フォームと紐付け --}}
                        <button type="submit" form="delete-student-form" class="btn-secondary">この生徒を削除</button>
                        <button type="submit" class="btn-primary">保存</button>
                    @else
                        {{-- どちらのボタンを押したかは name="next" の値で判別する --}}
                        <button name="next" value="faces" type="submit" class="btn-secondary">保存して顔写真を登録する</button>
                        <button name="next" value="list" type="submit" class="btn-secondary">保存のみ（顔写真は後で登録する）</button>
                    @endif
                </div>
            </form>

            {{-- 外部削除用フォーム群（ネスト回避のためにメインフォームの外へ配置） --}}
            @if ($student->exists)
                {{-- 生徒の削除用フォーム（year は、削除したあとに戻る一覧の年度） --}}
                @if ($editable)
                    <form id="delete-student-form" method="POST" action="{{ route('admin.students.destroy', [$student, 'year' => $year->year]) }}" onsubmit="return confirm('この生徒の顔写真・在籍・出席記録もすべて削除されます。削除しますか？')">
                        @csrf
                        @method('DELETE')
                    </form>
                @endif

                {{-- 顔写真の削除用フォーム --}}
                @foreach ($student->faceSamples as $sample)
                    <form id="delete-face-{{ $sample->id }}" method="POST" action="{{ route('admin.faces.destroy', $sample) }}">
                        @csrf
                        @method('DELETE')
                    </form>
                @endforeach
            @endif

        </div>
    </div>
</main>
@endsection