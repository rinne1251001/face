@extends('layouts.app')
@section('title', '授業一覧')
@push('styles')
<style>
    :root {
        /* ボーダー・ライン色 */
        --color-border-edit: #E0E4F3;
        --color-border-delete: #F0C5BF;

        /* 背景色（テーブル・バッジ・ボタン等） */
        --color-bg-edit: #EEF0F9;

        /* テキスト色（特定コンポーネント用） */
        --color-text-delete: #B85B50;
    }

    .subjects-count {
        color: var(--color-font-light);
        font-size: 13px;
        white-space: nowrap;
    }

    .subject-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        white-space: nowrap;
    }

    .subject-edit-button,
    .subject-delete-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 36px;
        padding: 8px 13px;
        border-radius: 7px;
        font-size: 12px;
        font-weight: 700;
        cursor: pointer;
        transition: opacity 0.2s;
    }

    .subject-edit-button {
        background: var(--color-bg-edit);
        color: var(--color-font);
        border: 1px solid var(--color-border-edit);
    }

    .subject-delete-button {
        background: var(--color-bg);
        color: var(--color-text-delete);
        border: 1px solid var(--color-border-delete);
    }

    .subject-edit-button:hover,
    .subject-delete-button:hover {
        opacity: 0.7;
    }
</style>
@endpush
@section('content')

<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>授業一覧（{{ $year->label }}）</h1>
            {{-- 読み取り専用の年度では、追加のボタンを出さない --}}
            @if ($year->isEditable())
                <div>
                    <a class="btn" href="{{ route('admin.subjects.create', ['year' => $year->year]) }}">＋ 授業を追加</a>
                </div>
            @endif
        </div>

        @include('admin.partials.year-switch', ['year' => $year])
        @include('admin.partials.year-lock-notice', ['year' => $year])

        <section aria-label="授業一覧">

            <div>
                <h2>登録済みの授業</h2>
                <span class="subjects-count">全 {{ $subjects->count() }} 件</span>
            </div>

            <div class ="table-container">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">期間</th>
                            <th scope="col">時限</th>
                            <th scope="col">授業名</th>
                            <th scope="col">クラス</th>
                            <th scope="col">受講生徒数</th>
                            <th scope="col">担当の教師</th>
                            <th scope="col">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($subjects as $subject)
                            <tr>
                                <td>{{ $subject->start_date?->format('n月j日') }} - {{ $subject->end_date?->format('n月j日') }}</td>
                                <td>{{ $subject->schedule_label }}</td>
                                <td><a href="{{ route('admin.subjects.show', $subject) }}">{{ $subject->name }}</a>
                                </td>
                                <td>{{ $subject->schoolClasses->pluck('name')->implode('・') ?: '—' }}</td>
                                <td>{{ $subject->students_count }}人</td>
                                <td>
                                    @forelse ($subject->teachers as $teacher)
                                        {{ $teacher->name }}@if (! $loop->last)、@endif
                                    @empty
                                        <span>未設定</span>
                                    @endforelse
                                </td>
                                <td>
                                    <div class="subject-actions">
                                        {{-- 読み取り専用の年度では、見るだけ（削除のボタンも出さない） --}}
                                        <a class="subject-edit-button" href="{{ route('admin.subjects.edit', $subject) }}">{{ $year->isEditable() ? '編集' : '詳細' }}</a>
                                        @if ($year->isEditable())
                                            <form method="POST" action="{{ route('admin.subjects.destroy', $subject) }}" class="inline"
                                                onsubmit="return confirm('この授業を削除しますか？受講・担当の設定も外れます。')">
                                                @csrf
                                                @method('DELETE')
                                                <button class="subject-delete-button">削除</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7">授業が登録されていません。</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</main>
@endsection
