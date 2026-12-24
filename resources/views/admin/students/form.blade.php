@extends('layouts.app')
@section('title', ($student->exists ? '生徒の編集' : '生徒の追加').'（'.$year->label.'）')
@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
.thumbs {
    border: 1px solid var(--color-main);
    border-radius: 10px;
    padding: 20px 30px;
    margin-top: 5px;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100px, 100%), 1fr));
    gap: 10px;
}
.thumbs figure {
    position: relative; /* × の位置の基準 */
    margin: 0;
}
.thumbs figure img {
    display: block;     /* 画像の下にすき間を作らない */
    width: 100%;
    aspect-ratio: 1;    /* 正方形にそろえる */
    object-fit: cover;
    border-radius: 6px;
}
/* 写真の右上の × ボタン */
.thumbs .photo-delete {
    position: absolute;
    top: 4px;
    right: 4px;
    width: 26px;
    height: 26px;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: rgba(0, 0, 0, .55);
    color: #fff;
    font-size: 16px;
    line-height: 1;
}
.thumbs .photo-delete:hover {
    background: var(--color-accent);
}
</style>
@endpush

@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $student->exists ? '生徒の編集' : '生徒の追加' }}（{{ $year->label }}）</h1>
            <a href="{{ route('admin.students.index', ['year' => $year->year]) }}" class="btn">一覧に戻る</a>
        </div>

        @include('admin.partials.year-lock-notice', ['year' => $year])

        @php
            $editable = $year->isEditable(); // false なら見るだけ（入力欄も保存ボタンも使えない）
        @endphp

        <div>
            {{-- メインフォーム（登録・更新用） --}}
            <form class="form" id="student-form" method="POST" action="{{ $student->exists ? route('admin.students.update', $student) : route('admin.students.store') }}">
                @csrf
                @if ($student->exists)
                    @method('PUT')
                @endif
                {{-- どの年度の在籍・授業を保存するか --}}
                <input type="hidden" name="year" value="{{ $year->year }}">

                <fieldset class="form" @disabled(! $editable)>
                    <div class="form-grid">
                        <div>
                            <div class="input">
                                <label for="name">名前</label>
                                <input id="name" name="name" value="{{ old('name', $student->name) }}" type="text" placeholder="例: 山田太郎" required>
                            </div>
                            @foreach ($errors->get('name') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="furigana">フリガナ</label>
                                <input id="furigana" name="furigana" value="{{ old('furigana', $student->furigana) }}" type="text" placeholder="例: ヤマダタロウ" required>
                            </div>
                            @foreach ($errors->get('furigana') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="student_number">学籍番号</label>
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
                                <label for="department_id">学科<span class="note">{{ $year->label }}の学科</span></label>
                                <select class="selectbox" id="department_id" name="department_id" required>
                                    <option value="" selected disabled>選択してください</option>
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
                                <label for="grade">学年</label>
                                <select class="selectbox" id="grade" name="grade" required>
                                    @for ($g = 1; $g <= $maxGrade; $g++)
                                        <option value="{{ $g }}" @selected((int) old('grade', $enrollment->grade) === $g)>{{ $g }}年</option>
                                    @endfor
                                </select>
                            </div>
                            @foreach ($errors->get('grade') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                    </div>

                    <div class="form-grid">
                        <div>
                            <div class="input">
                                <label for="school_class_id">クラス <span class="note">決まっていなければ「未定」</span></label>
                                <select class="selectbox" id="school_class_id" name="school_class_id">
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

                            {{-- クラスを替えたとき：いつから新しいクラスか。前の日までの出欠は、前のクラスで判定する（Roster\ChangeClass）
                                 クラスを選び直したとき（と、前のクラスがあるとき）だけ出す。出していないときは送らない（disabled） --}}
                            @if ($classHistory !== null)
                                @php
                                    $classMoved = (string) old('school_class_id', $enrollment->school_class_id) !== (string) $enrollment->school_class_id;
                                    $showSince = $classMoved || $classHistory['past'] !== [];
                                @endphp
                                <div class="input" id="class-since" style="margin-top: 10px;" @if (! $showSince) hidden @endif
                                    data-class="{{ $enrollment->school_class_id }}" data-since="{{ $classHistory['since'] }}"
                                    data-default="{{ $classHistory['default'] }}" data-keep="{{ $classHistory['past'] !== [] ? '1' : '0' }}">
                                    <label for="class_since">このクラスになった日 <span class="note">空なら、年度の最初から（入力の間違いを直すとき）</span></label>
                                    <input type="date" id="class_since" name="class_since" min="{{ $classHistory['min'] }}" max="{{ $classHistory['max'] }}"
                                        value="{{ old('class_since', $classMoved ? $classHistory['default'] : $classHistory['since']) }}" @disabled(! $showSince)>
                                    @if ($classHistory['past'] !== [])
                                        <small>前のクラス：{{ collect($classHistory['past'])->map(fn ($past) => "{$past['name']}（{$past['until']}まで）")->implode('・') }}</small>
                                    @endif
                                </div>
                                @foreach ($errors->get('class_since') as $message)
                                    <p class="input-error">{{ $message }}</p>
                                @endforeach
                            @endif
                        </div>
                        <div>
                            <div class="input">
                                <label for="attend_number">出席番号 <span class="note">クラスが決まってから入力</span></label>
                                <input id="attend_number" name="attend_number" value="{{ old('attend_number', $enrollment->attend_number) }}" type="text" placeholder="例: 14">
                            </div>
                            @foreach ($errors->get('attend_number') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                    </div>

                    {{-- 受講する授業（partials.subject-picker）。チェックを外して保存すると、その授業は外れる --}}
                    <div>
                        @include('admin.partials.subject-picker', ['note' => 'チェックを外して保存すると外れます', 'withRooms' => true])

                        @foreach (collect($errors->get('subject_ids'))->merge($errors->get('subject_ids.*'))->flatten() as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <label class="checkbox">
                            <input type="checkbox" name="is_active" value="1" @checked(session()->hasOldInput() ? old('is_active') : $student->is_active)>
                            <svg><use href="#check" /></svg>
                            照合の対象にする
                        </label>
                        {{-- 年度が終わる前に年度更新をした、卒業・退学する生徒（チェックを外して保存すると、すぐに停止する） --}}
                        @if ($student->activeUntil() !== null)
                            <p class="muted">年度更新で卒業・退学になったため、{{ $student->activeUntil()->format('Y/m/d') }}までが照合の対象です（次の日に、自動で停止します）。自動の停止を取りやめるときは、いちどチェックを外して保存してから、もう一度チェックを付けて保存してください。</p>
                        @endif
                    </div>
                </fieldset>

                {{-- 入力エラーは、それぞれの欄の下に出す。どの欄のものでもないエラーがあれば、ここに出す --}}
                @foreach (collect($errors->getMessages())->reject(fn ($messages, $key) => in_array(\Illuminate\Support\Str::before($key, '.'), ['name', 'furigana', 'student_number', 'department_id', 'grade', 'school_class_id', 'class_since', 'attend_number', 'subject_ids'], true))->flatten() as $message)
                    <p class="input-error">{{ $message }}</p>
                @endforeach

                {{-- 顔写真は年度に関係ないので、読み取り専用の年度でも登録・削除できる --}}
                @if ($student->exists)
                    <div>
                        <div style="display: flex; gap: 10px; align-items: flex-end;">
                            <label class="label">登録済みの顔写真（{{ $student->faceSamples->count() }}枚）</label>
                            <a class="btn" href="{{ route('admin.faces.create', $student) }}">カメラで顔写真を登録する</a>
                        </div>
                        <div class="thumbs">
                            @forelse ($student->faceSamples as $sample)
                                <figure>
                                    <img src="{{ route('admin.faces.image', $sample) }}" alt="">
                                    {{-- form属性で外側のフォームと紐付け（写真の右上の ×） --}}
                                    <button type="submit" form="delete-face-{{ $sample->id }}" class="photo-delete" aria-label="この写真を削除" title="削除" data-confirm-message="この写真を削除しますか？">×</button>
                                </figure>
                            @empty
                                <p>顔写真がまだありません</p>
                            @endforelse
                        </div>
                    </div>
                @endif

                <div class="form-btn-container">
                    @if (! $editable)
                        <span>読み取り専用のため、変更できません。</span>
                    @elseif ($student->exists)
                        {{-- form属性で外側の削除フォームと紐付け --}}
                        <button type="submit" class="btn">保存</button>
                        <button type="submit" form="delete-student-form" class="btn-white">この生徒を削除</button>
                    @else
                        {{-- どちらのボタンを押したかは name="next" の値で判別する --}}
                        <button name="next" value="faces" type="submit" class="btn">保存して顔写真を登録する</button>
                        <button name="next" value="list" type="submit" class="btn-white">保存のみ（顔写真は後で登録する）</button>
                    @endif
                </div>
            </form>

            {{-- 外部削除用フォーム群（ネスト回避のためにメインフォームの外へ配置） --}}
            @if ($student->exists)
                {{-- 生徒の削除用フォーム（year は、削除したあとに戻る一覧の年度） --}}
                @if ($editable)
                    <form id="delete-student-form" method="POST" action="{{ route('admin.students.destroy', [$student, 'year' => $year->year]) }}" data-confirm-message="この生徒の顔写真・在籍・受講する授業もすべて削除されます（出席記録がある生徒は削除できません）。削除しますか？">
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

        {{-- 休学・退学（年度の途中）。生徒の項目とは別に、ここだけで登録・取り消しをする（StudentLeaveController）
             入力エラーは、エラーの袋 leave と、入力した値 leave_input で戻ってくる（上の生徒のフォームの入力とは混ぜない） --}}
        @if ($student->exists)
            @php
                $leaveErrors = $errors->getBag('leave');
                $leaveInput = (array) session('leave_input', []);
                $withdrawalType = \App\Enums\StudentLeaveType::Withdrawal->value;
                $leaveType = $leaveInput['type'] ?? \App\Enums\StudentLeaveType::Leave->value;
            @endphp
            <hr>
            <div class="form">
                <h2 style="font-size: 1.4em; font-weight: bold;">休学・退学</h2>
                @if ($leaves->isEmpty())
                    <p>記録はありません。</p>
                @else
                    <div class="table-container">
                        <table>
                            <thead>
                                <tr><th>種類</th><th>期間</th><th>メモ</th><th>変更</th><th>取消</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($leaves as $leave)
                                    <tr>
                                        <td>{{ $leave->typeLabel() }}</td>
                                        <td>{{ $leave->periodLabel() }}</td>
                                        <td>{{ $leave->note }}</td>
                                        <td>
                                            {{-- 休学の最終日（復学の日が決まったら入れる。空にすると「未定」） --}}
                                            @unless ($leave->isWithdrawal())
                                                <form method="POST" action="{{ route('admin.students.leaves.update', $leave) }}" style="display:inline-flex; gap:6px; align-items:center">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="year" value="{{ $year->year }}">
                                                    最終日を
                                                    <input type="date" name="end_date" value="{{ $leave->end_date?->toDateString() }}"
                                                        min="{{ $leave->start_date->toDateString() }}" aria-label="休学の最終日">
                                                    <button type="submit">に変更</button>
                                                </form>
                                            @endunless
                                        </td>
                                        <td>
                                            @if (in_array($leave->id, $removableLeaveIds, true))
                                                <form method="POST" action="{{ route('admin.students.leaves.destroy', $leave) }}" style="display:inline"
                                                    data-confirm-message="{{ $leave->isWithdrawal() ? 'この退学を取り消して、照合の対象に戻しますか？（入校証は使用停止のままです）' : 'この休学を取り消しますか？' }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <input type="hidden" name="year" value="{{ $year->year }}">
                                                    <button type="submit" class="delete">取り消す</button>
                                                </form>
                                            @else
                                                <span class="muted">読み取り専用の年度</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <form class="form" method="POST" action="{{ route('admin.students.leaves.store', $student) }}" class="leave-form" id="leave-form">
                    @csrf
                    {{-- 登録したあとに戻る画面の年度 --}}
                    <input type="hidden" name="year" value="{{ $year->year }}">
                    <div>
                        <div class="input">
                            <label for="leave-type">種類</label>
                            <select class="selectbox" id="leave-type" name="type">
                                @foreach (\App\Enums\StudentLeaveType::cases() as $type)
                                    <option value="{{ $type->value }}" @selected($leaveType === $type->value)>{{ $type->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        @foreach ($errors->get('type') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div class="form-grid">
                        <div>
                            <div class="input">
                                <label for="leave-start" id="leave-start-label">{{ $leaveType === $withdrawalType ? '退学日' : '休学の初日' }}</label>
                                <input type="date" id="leave-start" name="start_date" value="{{ $leaveInput['start_date'] ?? '' }}" required>
                            </div>
                            @foreach ($errors->get('start_date') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                        <div>
                            <div class="input">
                                <label for="leave-end">休学の最終日<span class="note">（未定なら空欄）</span></label>
                                <input type="date" id="leave-end" name="end_date" value="{{ $leaveInput['end_date'] ?? '' }}" @disabled($leaveType === $withdrawalType)>
                            </div>
                            @foreach ($errors->get('end_date') as $message)
                                <p class="input-error">{{ $message }}</p>
                            @endforeach
                        </div>
                    </div>

                    <div>
                        <div class="input">
                            <label for="leave-note">メモ<span class="note">（任意）</span></label>
                            <input id="leave-note" name="note" maxlength="100" value="{{ $leaveInput['note'] ?? '' }}">
                        </div>
                        @foreach ($errors->get('note') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div class="form-btn-container">
                        <button type="submit" class="btn">登録する</button>
                    </div>
                </form>
            </div>
        @endif
        </div>
    </div>
</main>
@endsection

@push('scripts')
    <script nonce="{{ Vite::cspNonce() }}">
        // 「このクラスになった日」：クラスを選び直したら出して、初期値（もう出欠を取り始めていれば今日）を入れる。元のクラスに戻したら、元の日付にする
        document.addEventListener('DOMContentLoaded', () => {
            const box = document.getElementById('class-since');
            const select = document.getElementById('school_class_id');
            if (!box || !select) return;
            const input = box.querySelector('input');
            select.addEventListener('change', () => {
                const moved = select.value !== box.dataset.class;
                box.hidden = !moved && box.dataset.keep !== '1';
                input.disabled = box.hidden; // 出していないときは送らない
                input.value = moved ? box.dataset.default : box.dataset.since;
            });
        });

        // 休学・退学の欄：退学のときは「最終日」を使わない（退学日から先ずっと）
        document.addEventListener('DOMContentLoaded', () => {
            const type = document.getElementById('leave-type');
            if (!type) return;
            const withdrawalType = @json(\App\Enums\StudentLeaveType::Withdrawal->value);
            const end = document.getElementById('leave-end');
            const startLabel = document.getElementById('leave-start-label');
            const sync = () => {
                const withdrawal = type.value === withdrawalType;
                end.disabled = withdrawal;
                if (withdrawal) end.value = '';
                startLabel.textContent = withdrawal ? '退学日' : '休学の初日';
            };
            type.addEventListener('change', sync);
            document.getElementById('leave-form').addEventListener('submit', (e) => {
                if (type.value === withdrawalType && !confirm('退学を登録すると、照合の対象から外し、入校証を使用停止にします。登録しますか？')) {
                    e.preventDefault();
                }
            });
        });
    </script>
@endpush