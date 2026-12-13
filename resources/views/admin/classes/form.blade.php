@extends('layouts.app')
@section('title', ($schoolClass->exists ? 'クラスの編集' : 'クラスの追加').'（'.$year->label.'）')

@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $schoolClass->exists ? 'クラスの編集' : 'クラスの追加' }}（{{ $year->label }}）</h1>
        </div>

        @include('admin.partials.year-lock-notice', ['year' => $year])

        <form method="POST" action="{{ $schoolClass->exists ? route('admin.classes.update', $schoolClass) : route('admin.classes.store') }}">
            @csrf
            @if ($schoolClass->exists)
                @method('PUT')
            @else
                {{-- どの年度にクラスを作るか（編集のときは、クラスの年度のまま） --}}
                <input type="hidden" name="year" value="{{ $year->year }}">
            @endif

            {{-- 読み取り専用の年度では、入力欄をまとめて押せなくする --}}
            <fieldset @disabled(! $year->isEditable()) style="border: none; margin: 0; padding: 0;">
                <div>        
                    <div class="input">
                        <label for="name">クラス名</label>
                        <input name="name" value="{{ old('name', $schoolClass->name) }}" placeholder="例：1T1" required>
                    </div>
                     @error('year')
                        <p class="input-error">{{ $message }}</p>
                    @enderror
                </div>

                <p>
                    <label>学年<br>
                        <select class="selectbox" name="grade" required>
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}" @selected((int) old('grade', $schoolClass->grade) === $g)>{{ $g }}年</option>
                            @endfor
                        </select>
                    </label>
                </p>
                <p>
                    <label>ホームルームの教室<br>
                        <select class="selectbox"name="classroom_id">
                            <option value="">未設定</option>
                            @foreach ($classrooms as $classroom)
                                <option value="{{ $classroom->id }}" @selected(old('classroom_id', $schoolClass->classroom_id) == $classroom->id)>
                                    {{ $classroom->name }}（{{ $classroom->floor_label }}）
                                </option>
                            @endforeach
                        </select>
                    </label>
                    @if ($classrooms->isEmpty())
                        <br><small>教室がまだ登録されていません。</small>
                    @endif
                </p>

                {{-- 担任（何人でも・なしでも可）。教師の画面の「受け持ちクラス」と同じ設定 --}}
                <fieldset class="homeroom-teachers">
                    <legend>担任（なしでも可・何人でも選べます）</legend>
                    @if ($teachers->count() > 10)
                        {{-- name を付けないので、検索の文字そのものは送信されない --}}
                        <input type="search" id="teacher-filter" placeholder="名前・ログインIDで絞り込む" autocomplete="off" aria-label="担任の候補を絞り込む">
                    @endif
                    @forelse ($teachers as $teacher)
                        <label style="display:block" data-teacher-option="{{ mb_strtolower($teacher->name.' '.$teacher->login_id) }}">
                            <input type="checkbox" name="teacher_ids[]" value="{{ $teacher->id }}"
                                @checked(in_array($teacher->id, $selectedTeacherIds, true))>
                            {{ $teacher->name }} 先生
                            <span class="muted">（{{ $teacher->login_id }}{{ $teacher->can_login ? '' : '・ログインできない設定' }}）</span>
                        </label>
                    @empty
                        <p>教師がまだ登録されていません。</p>
                    @endforelse
                    @foreach (collect($errors->get('teacher_ids'))->merge($errors->get('teacher_ids.*'))->flatten()->unique() as $message)
                        <p class="input-error">{{ $message }}</p>
                    @endforeach
                </fieldset>
            </fieldset>
            @if ($errors->any())
                <ul class="error">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            @endif
            @if ($year->isEditable())
                <button>保存</button>
            @endif
        </form>
        <p><a href="{{ route('admin.classes.index', ['year' => $year->year]) }}">へ戻る</a></p>
    </div>
</main>
@endsection

@push('scripts')
    <script>
        // 担任の候補の絞り込み（全角・半角、大文字・小文字、空白の違いは無視する。チェックした教師は、絞り込んでも消さない）
        document.addEventListener('DOMContentLoaded', () => {
            const filter = document.getElementById('teacher-filter');
            if (!filter) return;
            const norm = (s) => String(s ?? '').normalize('NFKC').toLowerCase().replace(/\s+/g, '');
            filter.addEventListener('input', () => {
                const word = norm(filter.value);
                document.querySelectorAll('[data-teacher-option]').forEach((label) => {
                    const checked = label.querySelector('input').checked;
                    label.hidden = word !== '' && !checked && !norm(label.dataset.teacherOption).includes(word);
                });
            });
        });
    </script>
@endpush