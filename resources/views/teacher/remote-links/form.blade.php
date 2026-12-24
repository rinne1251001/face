@extends('layouts.app')
@section('title', $link->exists ? '出席URLの編集' : '出席URL発行')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=check,content_copy" />
<style nonce="{{ Vite::cspNonce() }}">
    /* 生徒に知らせる URL（読むだけ）とコピーのボタン */
    .remote-url-field {
        margin-bottom: 24px;
    }
    .remote-url {
        display: grid;
        grid-template-columns: 1fr auto;
        align-items: center;
        gap: 6px;
    }
    .copy-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 36px;
        min-height: 36px;
        border-radius: 7px;
        color: var(--color-main);
        cursor: pointer;
    }
    .copy-button:hover {
        opacity: 0.7;
    }
    .copy-button.is-copied {
        color: var(--color-font-light);
    }
    /* 授業の期間の外の日のときの確認 */
    #outside-term .flash-modal-content {
        display: grid;
        gap: 16px;
        padding: 32px 24px;
    }
    #outside-term h2 {
        color: var(--color-main);
        font-weight: bold;
    }
    #outside-term p {
        text-align: left;
    }
    #outside-term .button-group {
        justify-content: center;
    }
    .records {
        margin-top: 40px;
        display: grid;
        gap: 10px;
    }
    .records h2 {
        color: var(--color-main);
        font-weight: bold;
    }
    /* 要確認（同じ端末から何人も記録した）の印 */
    .records .review-mark {
        margin-left: 4px;
        padding: 0 6px;
        border-radius: 4px;
        font-size: 0.8em;
        font-weight: bold;
        background-color: var(--color-accent);
        color: var(--color-bg);
    }
    /* ブラウザ（User-Agent）は長いので、1行に収めて、全体はカーソルを乗せると出す */
    .records .user-agent {
        max-width: 24em;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
</style>
@endpush

@section('content')

    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $link->exists ? '出席URLの編集' : '出席URL発行' }}</h1>
            </div>

            {{-- 生徒に知らせる URL（発行したあとに出す。授業の連絡などに貼る） --}}
            @if ($link->exists)
                <div class="input remote-url-field">
                    <label for="remote_url">URL</label>
                    <div class="remote-url">
                        <input id="remote_url" value="{{ $link->url() }}" readonly>
                        @include('teacher.remote-links.partials.copy-button', ['url' => $link->url(), 'label' => '出席URLをコピー'])
                    </div>
                </div>
            @endif

            {{-- 1コマ（授業・日付・時限）に1本。授業は、今年度の、自分が担当する曜日がある授業（編集のときは、その出席URLの授業も）
                 授業名には、自分が担当する曜日と時限だけを添える（$dayLabels。RemoteLinkController::dayLabels()）
                 この出席URLで記録した出席があるときは、授業・日付・時限は変えられない（受付時間とキーワードは変えられる。RemoteLinkRequest） --}}
            <form class="form" id="remote-link-form" method="POST" action="{{ $link->exists ? route('teacher.remote-links.update', $link) : route('teacher.remote-links.store') }}">
                @csrf
                @if ($link->exists)
                    @method('PUT')
                @endif

                <div class="form-grid">
                    <div>
                        <div class="input">
                            <label for="subject_id">授業</label>
                            {{-- data-next … 授業を選んだときに、日付の欄に入れる日（発行のときだけ。下のスクリプト） --}}
                            <select class="selectbox" id="subject_id" name="subject_id" required>
                                <option value="">選んでください</option>
                                @foreach ($subjects as $subject)
                                    <option value="{{ $subject->id }}" data-next="{{ $nextDates[$subject->id] ?? '' }}" @selected((int) old('subject_id', $link->subject_id) === $subject->id)>{{ $subject->name }}（{{ $dayLabels[$subject->id] }}）</option>
                                @endforeach
                            </select>
                        </div>
                        @error('subject_id')
                            <p class="input-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <div class="input">
                            <label for="keyword">キーワード</label>
                            <input id="keyword" name="keyword" value="{{ old('keyword', $link->keyword) }}" maxlength="{{ \App\Models\RemoteLink::KEYWORD_MAX }}" autocomplete="off" required>
                        </div>
                        @error('keyword')
                            <p class="input-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="form-grid">
                    <div>
                        <div class="input">
                            <label for="date">日付</label>
                            <input type="date" id="date" name="date" value="{{ old('date', $link->date) }}" required>
                        </div>
                        @error('date')
                            <p class="input-error">{{ $message }}</p>
                        @enderror
                        @error('outside_term')
                            <p class="input-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <div class="input">
                            <label for="period">時限</label>
                            {{-- data-start・data-end … 時限を選んだときに、受付時間が空なら、その時限の時刻を入れる（下のスクリプト） --}}
                            <select class="selectbox" id="period" name="period" required>
                                <option value="">選んでください</option>
                                @foreach ($periods as $number => $times)
                                    <option value="{{ $number }}" data-start="{{ $times['start'] }}" data-end="{{ $times['end'] }}" @selected((int) old('period', $link->period) === $number)>{{ $number }}限（{{ ltrim($times['start'], '0') }}〜{{ ltrim($times['end'], '0') }}）</option>
                                @endforeach
                            </select>
                        </div>
                        @error('period')
                            <p class="input-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div>
                    <div class="input">
                        <label for="opens_at">出席確認時間</label>
                        <div class="input-data">
                            <input type="time" id="opens_at" name="opens_at" value="{{ old('opens_at', $link->opens_at) }}" aria-label="開始時間" required>
                            <span>～</span>
                            <input type="time" id="closes_at" name="closes_at" value="{{ old('closes_at', $link->closes_at) }}" aria-label="終了時間" required>
                        </div>
                    </div>
                    @error('opens_at')
                        <p class="input-error">{{ $message }}</p>
                    @enderror
                    @error('closes_at')
                        <p class="input-error">{{ $message }}</p>
                    @enderror
                </div>

                <button class="btn">{{ $link->exists ? '保存' : '発行' }}</button>
            </form>

            {{-- この出席URLで記録した出席（編集のときだけ）。IP アドレス・ブラウザは照合ログから（照合ログを消したあとの記録は「—」） --}}
            @if ($records !== null)
                <section class="records">
                    <h2>この出席URLで記録した出席（{{ $records->count() }}人）</h2>
                    <div class="table-container">
                        <table>
                            <thead>
                                <tr>
                                    <th>時刻</th>
                                    <th>学籍番号</th>
                                    <th>名前</th>
                                    <th>出欠</th>
                                    <th>端末</th>
                                    <th>IPアドレス</th>
                                    <th>ブラウザ</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($records as $record)
                                    <tr>
                                        <td>{{ $record->checked_at?->format('H:i:s') ?? '—' }}</td>
                                        <td>{{ $record->student?->student_number }}</td>
                                        <td>{{ $record->student?->name }}</td>
                                        <td>{{ $record->statusLabel() }}@if ($record->needs_review) <span class="review-mark" title="{{ $record->reviewNote() }}">要確認</span>@endif</td>
                                        {{-- 同じ端末から2人以上が記録していたら、端末ごとの印（A・B…）。ほかは空 --}}
                                        <td>{{ isset($sharedDevices[$record->id]) ? '同じ端末 '.$sharedDevices[$record->id] : '' }}</td>
                                        <td>{{ $record->matchLog?->ip_address ?? '—' }}</td>
                                        <td><div class="user-agent" title="{{ $record->matchLog?->user_agent }}">{{ $record->matchLog?->user_agent ?? '—' }}</div></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="7">まだ記録はありません。</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

        </div>
    </main>

    {{-- 授業の期間の外の日のときの確認（RemoteLinkRequest が outside_term のエラーで戻したとき。下のスクリプトで、開いたらすぐに出す）
         「発行する」を押すと、確かめた印（outside_term_ok）を付けて、上のフォームをそのまま送る --}}
    @error('outside_term')
        <dialog id="outside-term" class="flash-modal" aria-labelledby="outside-term-title">
            <div class="flash-modal-content">
                <h2 id="outside-term-title">授業の期間の外の日です</h2>
                <p>{{ $message }}</p>
                <p>この日に1人でも出席を記録すると、授業があった日として数えるので、出席を取らなかった受講生は欠席になります。</p>
                <div class="button-group">
                    <button type="button" class="btn-white" id="outside-term-back">戻って直す</button>
                    <button class="btn" form="remote-link-form" name="outside_term_ok" value="{{ \App\Http\Requests\Teacher\RemoteLinkRequest::outsideTermKey((int) old('subject_id'), (string) old('date')) }}">{{ $link->exists ? 'この日に変える' : 'この日で発行する' }}</button>
                </div>
            </div>
        </dialog>
    @enderror

@endsection
@push('scripts')
    @include('teacher.remote-links.partials.copy-script')
    <script nonce="{{ Vite::cspNonce() }}">
        // 授業の期間の外の日のときの確認（戻してきたときだけある）
        {
            const dialog = document.getElementById('outside-term');
            dialog?.showModal();
            document.getElementById('outside-term-back')?.addEventListener('click', () => dialog.close());
        }

        // 授業を選んだら、日付の欄に、その授業の次の日付を入れる（先生が日付を変えたあとは、そのままにする）
        {
            const date = document.getElementById('date');
            let filled = @json(old('date') === null ? $link->date : null); // 画面が入れた日付（はじめは、開いたときの日付）
            document.getElementById('subject_id').addEventListener('change', (event) => {
                const next = event.target.selectedOptions[0]?.dataset.next;
                if (!next || date.value !== filled) return;
                date.value = filled = next;
            });
        }

        // 時限を選んだら、受付時間が空のときだけ、その時限の授業の時刻を入れる（入れたあとで自由に変えられる）
        document.getElementById('period').addEventListener('change', (event) => {
            const option = event.target.selectedOptions[0];
            const opensAt = document.getElementById('opens_at');
            const closesAt = document.getElementById('closes_at');
            if (!option?.dataset.start) return;
            if (opensAt.value === '') opensAt.value = option.dataset.start;
            if (closesAt.value === '') closesAt.value = option.dataset.end;
        });
    </script>
@endpush