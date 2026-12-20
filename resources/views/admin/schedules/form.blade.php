@extends('layouts.app')
@section('title', '休校・振替・変則授業の登録')
@push('styles')
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0&icon_names=swap_horiz" />
    <style nonce="{{ Vite::cspNonce() }}">
        .tab-container {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            place-items: center;
        }

        .tab-item {
            background-color: color-mix(in srgb, var(--color-main), var(--color-bg) 50%);
            color: var(--color-bg);
            font: inherit;
            font-weight: bold;
            width: 100%;
            padding: 10px;
            border: none;
            text-align: center;
            cursor: pointer;
        }

        .tab-item[aria-selected="true"] {
            background-color: var(--color-main);
        }

        .view-content {
            width: 100%;
            background-color: var(--color-white);
            border: var(--color-main) 1px solid;
        }

        .view-content[hidden] {
            display: none;
        }

        .view-content form {
            display: grid;
            padding: 20px;
            gap: 10px;
        }

        /* 長い選択肢（週の一覧など）があっても、選択欄が画面の幅からはみ出さないようにする */
        .view-content form > div {
            min-width: 0;
        }

        .view-content select {
            max-width: 100%;
        }

        /* 休校・振替の日付（個別に選ぶ／期間で選ぶ） */
        .date-mode {
            display: flex;
            flex-wrap: wrap;
            gap: 5px 20px;
        }
        /* ラジオボタンには、.input の入力欄の見た目（背景・余白）を付けない */
        .input .date-mode input {
            padding: 0;
            background: none;
        }
        .date-list {
            display: grid;
            gap: 5px;
            margin-block: 5px;
        }
        .date-row {
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .date-range {
            display: grid;
            grid-template-columns: 1fr auto 1fr;
            align-items: center;
            gap: 3px;
        }
        .date-range[hidden],
        .date-list-field[hidden] {
            display: none;
        }

        /* クラスの授業変更：元の授業（左）⇄ 変更後（右）を並べる */
        .swap {
            display: grid;
            justify-content: center;
            align-content: center;
            grid-template-columns: 1fr 40px 1fr;
        }
        .swap-icon {
            display: grid;
            place-items: center;
        }
        .swap .material-symbols-outlined {
            color: var(--color-main);
        }
        .swap-from,
        .swap-to {
            display: grid;
            align-content: start;
            gap: 10px;
            border: var(--color-main) 4px solid;
            background-color: color-mix(in srgb, var(--color-sub), var(--color-bg) 50%);
            border-radius: 10px;
            padding: 10px;
        }

        /* 休講・授業を追加のときは、左右に並べない（枠も ⇄ も出さず、ほかの欄と同じように縦に並べる） */
        .swap.swap-off {
            grid-template-columns: 1fr;
            gap: 10px;
        }
        .swap.swap-off .swap-icon {
            display: none;
        }
        .swap.swap-off :is(.swap-from, .swap-to) {
            border: none;
            border-radius: 0;
            padding: 0;
        }
        /* 中の欄がすべて隠れている側は、場所も取らないようにする */
        .swap :is(.swap-from, .swap-to):not(:has(> :not([hidden]):not(:empty))) {
            display: none;
        }

        @media(max-width: 800px) {
            .swap {
                grid-template-columns: 1fr;
            }
            .swap .material-symbols-outlined {
                transform: rotate(90deg);
            }
        }
    </style>
@endpush

@section('content')
@php
    // バリデーションエラーで戻ってきたときは、送信した側のタブを開いた状態で表示する
    $activeTab = in_array(old('_tab'), ['special', 'change'], true) ? old('_tab') : 'day';

    // 休校・振替の日付：個別に選ぶ（dates）か、期間で選ぶ（range）か
    $dateMode = old('date_mode') === 'range' ? 'range' : 'dates';
    // 個別の日付の欄（入力エラーで戻ってきたときは、さっきの日付。なければ URL の ?date= の日付を1つ）
    $oldDates = old('dates');
    $dayDates = is_array($oldDates) ? array_values(array_filter($oldDates, 'is_string')) : [];
    if ($dayDates === []) {
        $dayDates = [$date ?? ''];
    }
@endphp
<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>休校・振替・変則授業の登録</h1>
        </div>

        <div>
            <div class="tab-container" role="tablist">
                <button type="button" class="tab-item" role="tab" id="tab-day"
                        aria-controls="panel-day"
                        aria-selected="{{ $activeTab === 'day' ? 'true' : 'false' }}">休校・振替</button>
                <button type="button" class="tab-item" role="tab" id="tab-special"
                        aria-controls="panel-special"
                        aria-selected="{{ $activeTab === 'special' ? 'true' : 'false' }}">変則授業</button>
                <button type="button" class="tab-item" role="tab" id="tab-change"
                        aria-controls="panel-change"
                        aria-selected="{{ $activeTab === 'change' ? 'true' : 'false' }}">クラス</button>
            </div>

            <div class="view-content" role="tabpanel" id="panel-day" aria-labelledby="tab-day" @if ($activeTab !== 'day') hidden @endif>
                <h2>休校・振替</h2>
                <form style="display: grid; gap: 20px;" method="POST" action="{{ route('admin.schedules.days.store') }}" id="day-form">
                    @csrf
                    <input type="hidden" name="_tab" value="day">

                    <div>
                        <div class="input">
                            {{-- 「日付」を押すと、いま出ている最初の日付の欄へ（for は下の JavaScript が切り替える） --}}
                            <label for="day-date-first" id="day-date-label">日付</label>
                            <div class="date-mode" role="radiogroup" aria-labelledby="day-date-label">
                                <label><input type="radio" name="date_mode" value="dates" @checked($dateMode === 'dates')> 個別</label>
                                <label><input type="radio" name="date_mode" value="range" @checked($dateMode === 'range')> 期間</label>
                            </div>

                            {{-- 個別に選ぶ --}}
                            <div class="date-list-field" id="day-dates-field" @if ($dateMode !== 'dates') hidden @endif>
                                <div class="date-list" id="day-date-list">
                                    @foreach ($dayDates as $value)
                                        <div class="date-row">
                                            <input type="date" name="dates[]" value="{{ $value }}" aria-label="日付" @if ($loop->first) id="day-date-first" @endif>
                                            <button type="button" class="date-remove" aria-label="この日付を消す">×</button>
                                        </div>
                                    @endforeach
                                </div>
                                <button type="button" id="day-date-add">＋ 日付を追加</button>
                            </div>

                            {{-- 期間で選ぶ --}}
                            <div class="date-range" id="day-range-field" @if ($dateMode !== 'range') hidden @endif>
                                <input type="date" id="day-start-date" name="start_date" value="{{ old('start_date', $date) }}" aria-label="開始日">
                                <span>～</span>
                                <input type="date" id="day-end-date" name="end_date" value="{{ old('end_date', $date) }}" aria-label="終了日">
                            </div>
                        </div>

                        {{-- 日付のエラー（どの欄のものも、ここにまとめて出す） --}}
                        @foreach (collect(['date', 'date_mode', 'dates', 'dates.*', 'start_date', 'end_date'])->flatMap(fn ($key) => \Illuminate\Support\Arr::flatten($errors->get($key))) as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <label for="day_of_week">その日の授業</label>
                        <select class="selectbox" id="day_of_week" name="day_of_week">
                            <option value="">授業なし（休校・学校行事など）</option>
                            @foreach (\App\Models\Subject::DAYS as $number => $label)
                                <option value="{{ $number }}" @selected(old('day_of_week') == $number)>{{ $label }}曜日の時間割で授業</option>
                            @endforeach
                        </select>

                        <p id="day-multi-note" class="muted" hidden>2日以上を選んだときは「授業なし（休校）」だけ登録できます。振替は1日ずつ登録してください。</p>
                        @foreach ($errors->get('day_of_week') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    {{-- 曜日を選んだときだけ出る。選択肢（日付の年度の週）は、下の JavaScript が並べる --}}
                    <div id="day-week-field" hidden>
                        <label for="day-week">どの週の時間割か</label>
                        <select class="selectbox" id="day-week" name="week" data-old="{{ old('week') }}">
                            <option value="">先に日付を選んでください</option>
                        </select>
                        {{-- 例：→ 11月3日（火・文化の日）の時間割で授業します --}}
                        <p id="day-week-preview" aria-live="polite"></p>
                        @foreach ($errors->get('week') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <div class="input">
                            <label for="day-note">メモ（任意）</label>
                            <input id="day-note" name="note" value="{{ old('note') }}" maxlength="100" placeholder="例：文化祭、11/3の振替">
                        </div>
                        @foreach ($errors->get('note') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <button class="btn">登録する</button>
                    </div>
                </form>
            </div>

            <div class="view-content" role="tabpanel" id="panel-special" aria-labelledby="tab-special" @if ($activeTab !== 'special') hidden @endif>
                <h2>変則授業</h2>
                <form method="POST" action="{{ route('admin.schedules.special-classes.store') }}">
                    @csrf
                    <input type="hidden" name="_tab" value="special">

                    <div>
                        <label for="subject_id">授業</label>
                        <select class="selectbox" id="subject_id" name="subject_id" required>
                            <option value="">選択してください</option>
                            @foreach ($subjects as $subject)
                                <option value="{{ $subject->id }}" @selected(old('subject_id') == $subject->id)>{{ $subject->name }}（{{ $subject->academicYear->label }}）</option>
                            @endforeach
                        </select>
                        @foreach ($errors->get('subject_id') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <div class="input">
                            <label for="special-date">日付</label>
                            <input id="special-date" type="date" name="date" value="{{ old('date', $date) }}" required>
                        </div>
                        @foreach ($errors->get('date') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <label for="special-period-start">時限</label>
                        <select class="selectbox" name="period_start" id="special-period-start" aria-label="開始時限">
                            @for ($p = 1; $p <= \App\Models\Subject::maxPeriod(); $p++)
                                <option value="{{ $p }}" @selected(old('period_start', 1) == $p)>{{ $p }}限</option>
                            @endfor
                        </select>
                        〜
                        <select class="selectbox" name="period_end" id="special-period-end" aria-label="終了時限">
                            @for ($p = 1; $p <= \App\Models\Subject::maxPeriod(); $p++)
                                <option value="{{ $p }}" @selected(old('period_end', 1) == $p)>{{ $p }}限</option>
                            @endfor
                        </select>
                        @foreach (collect($errors->get('period_start'))->merge($errors->get('period_end')) as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <div class="input">
                            <label for="special-note">メモ（任意）</label>
                            <input id="special-note" name="note" value="{{ old('note') }}" maxlength="100" placeholder="例：特別講義">
                        </div>
                        @foreach ($errors->get('note') as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    </div>

                    <div>
                        <button class="btn">登録する</button>
                    </div>
                </form>
            </div>

            <div class="view-content" role="tabpanel" id="panel-change" aria-labelledby="tab-change" @if ($activeTab !== 'change') hidden @endif>
                <h2>クラスの授業変更</h2>
                <form method="POST" action="{{ route('admin.schedules.lesson-changes.store') }}" id="change-form"
                      data-lessons-url="{{ route('admin.schedules.lessons') }}"
                      data-old-lesson="{{ old('lesson') }}" data-old-to-lesson="{{ old('to_lesson') }}">
                    @csrf
                    <input type="hidden" name="_tab" value="change">

                    <div>
                        <label for="change-class">クラス</label>
                        <select class="selectbox" id="change-class" name="school_class_id" required>
                            <option value="">選択してください</option>
                            @foreach ($classes as $class)
                                <option value="{{ $class->id }}" @selected(old('school_class_id') == $class->id)>{{ $class->name }}（{{ $class->academicYear->label }}）</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="change-type">変更の種類</label>
                        <select class="selectbox"id="change-type" name="type" required>
                            @foreach (\App\Models\ClassLessonChange::TYPES as $value => $label)
                                <option value="{{ $value }}" @selected(old('type', 'change') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>


                    {{-- 元の授業（左）⇄ 変更後（右）。変更の種類によって、下の JavaScript が並べ方を変える
                         ・移動・入れ替え：日付も左に入れて、相手の日付と左右に並べる
                         ・別の授業に変更：日付は上に出して、授業 ⇄ 代わりにする授業 を左右に並べる
                         ・休講・授業を追加：左右に並べない（相手がないので、⇄ も枠も出さない） --}}
                    <div class="swap" id="change-swap">
                        <div class="swap-from">
                            {{-- 日付の欄（種類によって、ここか、⇄ の上に置かれる） --}}
                            <div id="change-date-field">
                                <div class="input">
                                    <label for="change-date">日付</label>
                                    <input id="change-date" type="date" name="date" value="{{ old('date', $date) }}" required>
                                </div>
                            </div>

                            <div data-show-for="change cancel move swap">
                                <label for="change-lesson">授業</label>
                                <select class="selectbox" id="change-lesson" name="lesson" data-lessons-for="change-date">
                                    <option value="">クラスと日付を選んでください</option>
                                </select>
                            </div>

                            {{-- 2時限以上続く授業のときだけ出る（一部の時限だけ変えるとき）。出し入れは下の JavaScript がする --}}
                            <div data-periods-for="change-lesson" hidden
                                    data-old-start="{{ old('lesson_period_start') }}" data-old-end="{{ old('lesson_period_end') }}">
                                <span>変更する時限</span>
                                <select name="lesson_period_start" aria-label="変更する時限（開始）"></select>
                                〜
                                <select name="lesson_period_end" aria-label="変更する時限（終了）"></select>
                            </div>
                        </div>

                        <div class="swap-icon">
                            <span class="material-symbols-outlined" aria-hidden="true">swap_horiz</span>
                        </div>

                        <div class="swap-to">
                            <div data-show-for="change add">
                                <label for="change-to-subject">代わりにする授業</label>
                                <select class="selectbox" id="change-to-subject" name="to_subject_id">
                                    <option value="">選択してください</option>
                                    @foreach ($subjects as $subject)
                                        <option value="{{ $subject->id }}" @selected(old('to_subject_id') == $subject->id)>{{ $subject->name }}（{{ $subject->academicYear->label }}）</option>
                                    @endforeach
                                </select>
                            </div>

                            {{-- data-show-for は外側の div に付ける（.input は display: grid なので、hidden を付けても隠れないため） --}}
                            <div data-show-for="move swap">
                                <div class="input">
                                    <label for="change-to-date">移動先・入れ替える相手の日付</label>
                                    <input id="change-to-date" type="date" name="to_date" value="{{ old('to_date') }}">
                                </div>
                            </div>

                            <div data-show-for="swap">
                                <label for="change-to-lesson">入れ替える相手の授業</label>
                                <select class="selectbox" id="change-to-lesson" name="to_lesson" data-lessons-for="change-to-date">
                                    <option value="">相手の日付を選んでください</option>
                                </select>
                            </div>

                            {{-- 相手の授業が2時限以上続くときだけ出る（一部の時限だけ入れ替えるとき） --}}
                            <div data-periods-for="change-to-lesson" hidden
                                    data-old-start="{{ old('to_lesson_period_start') }}" data-old-end="{{ old('to_lesson_period_end') }}">
                                <span>入れ替える時限</span>
                                <select name="to_lesson_period_start" aria-label="入れ替える時限（開始）"></select>
                                〜
                                <select name="to_lesson_period_end" aria-label="入れ替える時限（終了）"></select>
                            </div>
                            <p id="swap-hint" class="muted" aria-live="polite"></p>

                            {{-- 移動先・追加する時限（移動のときは、元の授業と同じ時限の数に自動でそろえる） --}}
                            <div data-show-for="move add">
                                <label for="change-to-period-start">移動先・追加する時限</label>
                                <select name="to_period_start" id="change-to-period-start" aria-label="開始時限">
                                    @for ($p = 1; $p <= \App\Models\Subject::maxPeriod(); $p++)
                                        <option value="{{ $p }}" @selected(old('to_period_start', 1) == $p)>{{ $p }}限</option>
                                    @endfor
                                </select>
                                〜
                                <select name="to_period_end" id="change-to-period-end" aria-label="終了時限">
                                    @for ($p = 1; $p <= \App\Models\Subject::maxPeriod(); $p++)
                                        <option value="{{ $p }}" @selected(old('to_period_end', 1) == $p)>{{ $p }}限</option>
                                    @endfor
                                </select>
                            </div>
                        </div>
                    </div>

                    <div>
                        <div class="input">
                            <label for="change-note">メモ（任意）</label>
                            <input id="change-note" name="note" value="{{ old('note') }}" maxlength="100" placeholder="例：先生の出張のため">
                        </div>
                    </div>

                    @if (old('_tab') === 'change' && $errors->any())
                        @foreach ($errors->all() as $message)
                            <p class="input-error">{{ $message }}</p>
                        @endforeach
                    @endif

                    <div>
                        <button class="btn">登録する</button>
                    </div>
                </form>
            </div>
        </div>

        <p><a href="{{ route('admin.schedules.index') }}">スケジュールへ戻る</a></p>
    </div>
</main>
@endsection

@push('scripts')
    <script type="module" nonce="{{ Vite::cspNonce() }}">
        document.querySelectorAll('[role="tablist"]').forEach((tablist) => {
            tablist.addEventListener('click', (event) => {
                const clicked = event.target.closest('[role="tab"]');
                if (!clicked) return;

                tablist.querySelectorAll('[role="tab"]').forEach((tab) => {
                    const selected = tab === clicked;
                    tab.setAttribute('aria-selected', selected);
                    document.getElementById(tab.getAttribute('aria-controls')).hidden = !selected;
                });
            });
        });

        // 休校・振替：日付（個別に選ぶ／期間で選ぶ）と、「どの週の」曜日の時間割で授業をするかを選ぶ
        const dayForm = document.getElementById('day-form');
        if (dayForm) {
            const weekData = @json($weekData); // { years: [{ label, start, end }], offDays: { 日付: '文化の日' } }
            const DAYS = ['', '月', '火', '水', '木', '金', '土', '日'];
            const modeInputs = dayForm.querySelectorAll('input[name="date_mode"]');
            const datesField = document.getElementById('day-dates-field');
            const dateList = document.getElementById('day-date-list');
            const rangeField = document.getElementById('day-range-field');
            const startInput = document.getElementById('day-start-date');
            const endInput = document.getElementById('day-end-date');
            const dateLabel = document.getElementById('day-date-label');
            const daySelect = document.getElementById('day_of_week');
            const multiNote = document.getElementById('day-multi-note');
            const weekField = document.getElementById('day-week-field');
            const weekSelect = document.getElementById('day-week');
            const preview = document.getElementById('day-week-preview');

            // 日付の計算（時差でずれないように、UTC の 0 時として扱う）
            const parse = (text) => new Date(`${text}T00:00:00Z`);
            const format = (date) => date.toISOString().slice(0, 10);          // '2026-11-03'
            const addDays = (date, days) => new Date(date.getTime() + days * 86400000);
            const mondayOf = (date) => addDays(date, -((date.getUTCDay() + 6) % 7)); // その週の月曜日
            const md = (date) => `${date.getUTCMonth() + 1}/${date.getUTCDate()}`;  // '11/3'
            const yearOf = (text) => weekData.years.find((year) => year.start <= text && text <= year.end) ?? null;

            const mode = () => dayForm.querySelector('input[name="date_mode"]:checked')?.value ?? 'dates';
            const dateInputs = () => [...dateList.querySelectorAll('input[type="date"]')];

            // 選んでいる日付が何日か（期間なら開始日〜終了日の日数。終了日が前なら 0）
            const dayCount = () => {
                if (mode() === 'range') {
                    if (!startInput.value || !endInput.value) return startInput.value || endInput.value ? 1 : 0;
                    return Math.max(0, Math.round((parse(endInput.value) - parse(startInput.value)) / 86400000) + 1);
                }
                return new Set(dateInputs().map((input) => input.value).filter(Boolean)).size;
            };
            // 1日だけ選んでいるときの、その日付（振替の週を決めるのに使う）。2日以上や未入力なら ''
            const singleDate = () => {
                if (dayCount() !== 1) return '';
                return mode() === 'range'
                    ? (startInput.value || endInput.value)
                    : dateInputs().map((input) => input.value).find(Boolean) ?? '';
            };

            // 個別の日付の欄を1つ増やす（いちばん下の欄の次の日を入れておく）
            const addDateRow = () => {
                const last = dateInputs().at(-1);
                const row = dateList.querySelector('.date-row').cloneNode(true);
                const input = row.querySelector('input');
                input.removeAttribute('id'); // id は最初の欄だけ（同じ id が2つにならないように）
                input.value = last?.value ? format(addDays(parse(last.value), 1)) : '';
                dateList.append(row);
                input.focus();
                update();
            };
            // 個別の日付の欄を消す（最後の1つは消さずに、空にする）
            const removeDateRow = (row) => {
                if (dateInputs().length > 1) row.remove();
                else row.querySelector('input').value = '';
                update();
            };

            // 週を自分で選んだか（選んでいなければ、日付を変えたときに「この日の週」に合わせる）
            let touched = weekSelect.dataset.old !== '';
            // 2日以上を選んで「授業なし」に戻す前に、選んでいた曜日（1日に戻したら、元に戻す）
            let savedDay = '';

            // 選んだ日付の年度の週を、選択肢に並べる（その週の祝日・休校の日も添える）
            const buildWeeks = () => {
                const keep = touched ? (weekSelect.value || weekSelect.dataset.old) : '';
                const date = singleDate();
                const year = yearOf(date);
                weekSelect.innerHTML = '';
                if (!year) {
                    weekSelect.add(new Option(date ? 'この日付は、どの年度にも入っていません' : '先に日付を選んでください', ''));
                    showPreview();
                    return;
                }

                const own = format(mondayOf(parse(date))); // この日の週
                for (let monday = mondayOf(parse(year.start)); format(monday) <= year.end; monday = addDays(monday, 7)) {
                    const notes = [];
                    for (let i = 0; i < 7; i++) {
                        const day = addDays(monday, i);
                        const off = weekData.offDays[format(day)];
                        if (off) notes.push(`${md(day)} ${off}`);
                    }
                    const value = format(monday);
                    const label = `${md(monday)}〜${md(addDays(monday, 6))}の週`
                        + (value === own ? '（この日の週）' : '')
                        + (notes.length ? `　${notes.join('・')}` : '');
                    weekSelect.add(new Option(label, value));
                }
                // 自分で選んだ週が、この年度にもあればそのまま。なければ「この日の週」
                const options = [...weekSelect.options].map((option) => option.value);
                weekSelect.value = options.includes(keep) ? keep : own;
                showPreview();
            };

            // 曜日を選んだときだけ週の欄を出し、何月何日の時間割になるかを表示する
            const showPreview = () => {
                const day = Number(daySelect.value);
                weekField.hidden = !day;
                weekSelect.disabled = !day; // 授業なし（休校）のときは送らない
                preview.textContent = '';
                if (!day || !weekSelect.value) return;

                const date = singleDate();
                const target = addDays(parse(weekSelect.value), day - 1);
                const key = format(target);
                const year = yearOf(date);
                const off = weekData.offDays[key];
                const label = `${target.getUTCMonth() + 1}月${target.getUTCDate()}日（${DAYS[day]}${off ? `・${off}` : ''}）`;
                if (year && (key < year.start || key > year.end)) {
                    preview.textContent = `→ ${label}は${year.label}の外です。ほかの週か曜日を選んでください。`;
                } else if (key === date) {
                    preview.textContent = '→ この日自身の時間割で授業します（祝日に授業をするときなど）。';
                } else {
                    preview.textContent = `→ ${label}の時間割で授業します。`;
                }
            };

            // 日付の選び方・日付が変わったとき：使う欄だけ見せて送り（見せない欄は disabled にして送らない）、
            // 2日以上なら「授業なし（休校）」だけにする
            const update = () => {
                const isRange = mode() === 'range';
                datesField.hidden = isRange;
                rangeField.hidden = !isRange;
                dateInputs().forEach((input) => { input.disabled = isRange; });
                startInput.disabled = endInput.disabled = !isRange;
                // 「日付」の文字を押したときに入る欄（期間なら開始日、個別なら最初の日付の欄）
                const first = dateInputs()[0];
                if (first && !first.id) first.id = 'day-date-first'; // 最初の欄を消したときは、次の欄が最初になる
                dateLabel.htmlFor = isRange ? startInput.id : first.id;

                const multi = dayCount() > 1;
                if (multi && !daySelect.disabled) {
                    savedDay = daySelect.value;
                    daySelect.value = '';
                } else if (!multi && daySelect.disabled) {
                    daySelect.value = savedDay;
                }
                daySelect.disabled = multi;
                multiNote.hidden = !multi;
                buildWeeks();
            };

            modeInputs.forEach((input) => input.addEventListener('change', update));
            dayForm.addEventListener('input', (event) => {
                if (event.target.matches('input[type="date"]')) update();
            });
            document.getElementById('day-date-add').addEventListener('click', addDateRow);
            dateList.addEventListener('click', (event) => {
                const button = event.target.closest('.date-remove');
                if (button) removeDateRow(button.closest('.date-row'));
            });
            daySelect.addEventListener('change', showPreview);
            weekSelect.addEventListener('change', () => { touched = true; showPreview(); });
            update();
        }

        // クラスの授業変更：種類に合わせて入力欄を出し分け、クラスと日付からその日の授業を読み込む
        const changeForm = document.getElementById('change-form');
        if (changeForm) {
            const typeSelect = document.getElementById('change-type');
            const classSelect = document.getElementById('change-class');

            const lessonSelect = document.getElementById('change-lesson');
            const toLessonSelect = document.getElementById('change-to-lesson');
            const toPeriodStart = document.getElementById('change-to-period-start');
            const toPeriodEnd = document.getElementById('change-to-period-end');
            const swapHint = document.getElementById('swap-hint');
            const swapBox = document.getElementById('change-swap');
            const dateField = document.getElementById('change-date-field');

            // 「時限」の欄（授業の select の下にある data-periods-for の div）
            const periodBox = (select) => changeForm.querySelector(`[data-periods-for="${select.id}"]`);

            // 選んでいる授業の時限（例：「2:3:5」→ [3, 5]）。選んでいなければ null
            const lessonRange = (select) => {
                const [, from, to] = (select.value || '').split(':').map(Number);
                return from ? [from, to] : null;
            };

            // いま選んでいる時限（「時限」の欄が出ていればその値、出ていなければ授業の全部）
            const selectedRange = (select) => {
                const box = periodBox(select);
                if (!box.hidden) {
                    const [start, end] = box.querySelectorAll('select');
                    return [Number(start.value), Number(end.value)];
                }
                return lessonRange(select);
            };
            const count = (range) => (range ? range[1] - range[0] + 1 : 0);

            // 選んだ授業が2時限以上続くときだけ「時限」の欄を出し、その授業の時限の中から選べるようにする
            // start・end … 選んでおく時限（省略すると授業の全部）
            const updatePeriods = (select, start = null, end = null) => {
                const box = periodBox(select);
                const [startSelect, endSelect] = box.querySelectorAll('select');
                const range = select.disabled ? null : lessonRange(select);
                const multi = range !== null && range[1] > range[0];
                box.hidden = !multi;
                startSelect.disabled = endSelect.disabled = !multi; // 出ていないときは送らない
                if (!multi) return;

                const [from, to] = range;
                const fit = (value, fallback) => Math.min(Math.max(Number(value) || fallback, from), to);
                const fill = (sel, value) => {
                    sel.innerHTML = '';
                    for (let p = from; p <= to; p++) sel.add(new Option(`${p}限`, p, false, p === value));
                };
                fill(startSelect, fit(start, from));
                fill(endSelect, fit(end, to));
            };

            // 入れ替えのとき：相手の時限の数を、元の授業の時限の数にそろえる
            // （1時限の授業と3〜5限の授業なら、相手は「3限」だけにしておく。どの時限かは選び直せる）
            const matchSwap = () => {
                const want = count(selectedRange(lessonSelect));
                const range = lessonRange(toLessonSelect);
                if (typeSelect.value !== 'swap' || !want || !range || count(range) < want) return;
                const current = selectedRange(toLessonSelect)[0];
                const start = Math.min(current, range[1] - want + 1);
                updatePeriods(toLessonSelect, start, start + want - 1);
            };

            // 移動のとき：移動先の終了時限を、元の授業と同じ時限の数になるようにする
            const matchMove = () => {
                const want = count(selectedRange(lessonSelect));
                if (typeSelect.value !== 'move' || !want) return;
                toPeriodEnd.value = String(Math.min(Number(toPeriodStart.value) + want - 1, toPeriodEnd.options.length));
            };

            // 入れ替えの時限の数を表示する（そろっていなければ注意を出す）
            const showHint = () => {
                const a = count(selectedRange(lessonSelect));
                const b = count(selectedRange(toLessonSelect));
                swapHint.textContent = a && b
                    ? `元の授業：${a}時限 ⇄ 相手：${b}時限${a === b ? '' : '（時限の数をそろえてください）'}`
                    : '';
            };

            // 日付の欄の置き場所と、左右（⇄）に並べるかどうかを、種類に合わせる
            //   移動・入れ替え … 日付も左（元の授業の側）に入れて、右の「相手の日付」と並べる
            //   別の授業に変更 … 日付は ⇄ の上に出す（授業 ⇄ 代わりにする授業 だけを並べる）
            //   休講・授業を追加 … 相手がないので、左右に並べない
            const arrange = () => {
                const type = typeSelect.value;
                if (['move', 'swap'].includes(type)) {
                    swapBox.querySelector('.swap-from').prepend(dateField);
                } else {
                    swapBox.before(dateField);
                }
                swapBox.classList.toggle('swap-off', ['cancel', 'add'].includes(type));
            };

            // 種類に関係する欄だけ見せる（data-show-for="change add" など）。見せない欄は送らない
            const toggleFields = () => {
                arrange();
                changeForm.querySelectorAll('[data-show-for]').forEach((field) => {
                    const show = field.dataset.showFor.split(' ').includes(typeSelect.value);
                    field.hidden = !show;
                    field.querySelectorAll('input, select').forEach((input) => { input.disabled = !show; });
                });
                // 「時限」の欄は、選んだ授業によって出す・出さないが決まるので、改めて決め直す
                [lessonSelect, toLessonSelect].forEach((select) => {
                    const [start, end] = selectedRange(select) ?? [null, null];
                    updatePeriods(select, start, end);
                });
            };

            // 授業の一覧を読み込む（select の data-lessons-for に、日付の入力欄の id が入っている）
            // selected … 読み込んだあとに選んでおく授業（省略すると、いま選んでいる授業のまま）
            // periods  … 読み込んだあとに選んでおく時限 [開始, 終了]（省略すると授業の全部）
            const loadLessons = async (select, selected = select.value, periods = [null, null]) => {
                // 読み込みの番号。続けて読み込んだときは、古い結果で上書きしないようにする
                const token = String(Number(select.dataset.token ?? 0) + 1);
                select.dataset.token = token;

                const date = document.getElementById(select.dataset.lessonsFor).value;
                if (!classSelect.value || !date) {
                    select.innerHTML = '<option value="">クラスと日付を選んでください</option>';
                    updatePeriods(select);
                    showHint();
                    return;
                }
                const url = new URL(changeForm.dataset.lessonsUrl);
                url.searchParams.set('school_class_id', classSelect.value);
                url.searchParams.set('date', date);
                const res = await fetch(url, { headers: { Accept: 'application/json' } });
                const lessons = res.ok ? await res.json() : [];
                if (select.dataset.token !== token) return; // もっと新しい読み込みが始まっている
                select.innerHTML = lessons.length
                    ? '<option value="">選択してください</option>'
                    : '<option value="">この日、このクラスの授業はありません</option>';
                lessons.forEach((lesson) => select.add(new Option(lesson.label, lesson.value, false, lesson.value === selected)));
                updatePeriods(select, ...periods);
                showHint();
            };

            typeSelect.addEventListener('change', () => { toggleFields(); matchSwap(); matchMove(); showHint(); });
            classSelect.addEventListener('change', () => { loadLessons(lessonSelect); loadLessons(toLessonSelect); });
            document.getElementById('change-date').addEventListener('change', () => loadLessons(lessonSelect));
            document.getElementById('change-to-date').addEventListener('change', () => loadLessons(toLessonSelect));

            // 授業を選び直したら、時限はその授業の全部にしてから、入れ替え・移動の時限の数をそろえる
            lessonSelect.addEventListener('change', () => { updatePeriods(lessonSelect); matchSwap(); matchMove(); showHint(); });
            toLessonSelect.addEventListener('change', () => { updatePeriods(toLessonSelect); matchSwap(); showHint(); });

            // 「時限」を変えたとき（開始が終了より後になったら、終了を開始に合わせる）
            [lessonSelect, toLessonSelect].forEach((select) => {
                const [startSelect, endSelect] = periodBox(select).querySelectorAll('select');
                startSelect.addEventListener('change', () => {
                    if (Number(endSelect.value) < Number(startSelect.value)) endSelect.value = startSelect.value;
                    if (select === lessonSelect) { matchSwap(); matchMove(); }
                    showHint();
                });
                endSelect.addEventListener('change', () => {
                    if (Number(endSelect.value) < Number(startSelect.value)) startSelect.value = endSelect.value;
                    if (select === lessonSelect) { matchSwap(); matchMove(); }
                    showHint();
                });
            });
            toPeriodStart.addEventListener('change', matchMove);

            // 入力エラーで戻ってきたときは、さっき選んだ授業と時限を選び直しておく
            const oldPeriods = (select) => [periodBox(select).dataset.oldStart || null, periodBox(select).dataset.oldEnd || null];
            toggleFields();
            loadLessons(lessonSelect, changeForm.dataset.oldLesson, oldPeriods(lessonSelect));
            loadLessons(toLessonSelect, changeForm.dataset.oldToLesson, oldPeriods(toLessonSelect));
        }
    </script>
@endpush