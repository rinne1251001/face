@extends('layouts.app')
@section('title', '出席URL一覧')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=check,content_copy" />
<style nonce="{{ Vite::cspNonce() }}">
    .remote-links td > div {
        display: flex;
        align-items: center;
        gap: 8px;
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
    /* 受付中の出席URL */
    .remote-links .is-open {
        display: inline-block;
        margin-left: 6px;
        padding: 0 6px;
        border-radius: 4px;
        font-size: 0.8em;
        font-weight: bold;
        background-color: var(--color-main);
        color: var(--color-bg);
    }
</style>
@endpush
@section('content')

<main class="main">
    <div class="content-wrapper">

        <div class="page-header">
            <h1>出席URL一覧</h1>
            <div>
                <a href="{{ route('teacher.remote-links.create') }}" class="btn">URL発行</a>
            </div>
        </div>

        {{-- 自分が担当している授業の出席URL（同じ授業の担当なら、ほかの先生が発行したものも出す。新しい日付から）
             期間 … 授業のコマ（日付・時限）と、受付時間（先生が決めた時間。教室のカメラの受付時間とは別）
             人数 … この出席URLで記録した出席の数
             コピー … 生徒に知らせる URL（/remote/{token}）をクリップボードに入れる --}}
        <div>
            <p class="table-cnt">全{{ $links->total() }}件</p>
            <div class="table-container remote-links">
                <table>
                    <thead>
                        <tr>
                            <th>授業名</th>
                            <th>期間</th>
                            <th>キーワード</th>
                            <th>人数</th>
                            <th>操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($links as $link)
                            <tr>
                                <td>{{ $link->subject?->name }}</td>
                                <td>
                                    {{ $link->lessonLabel() }} {{ $link->timeLabel() }}
                                    @if ($link->window()->isOpenAt($now))
                                        <span class="is-open">受付中</span>
                                    @endif
                                </td>
                                <td>{{ $link->keyword }}</td>
                                <td>{{ $link->attendances_count }}人</td>
                                <td>
                                    <div>
                                        @include('teacher.remote-links.partials.copy-button', [
                                            'url' => $link->url(),
                                            'label' => ($link->subject?->name ?? '').' '.$link->lessonLabel().'の出席URLをコピー',
                                        ])
                                        <a class="edit-button" href="{{ route('teacher.remote-links.edit', $link) }}">編集</a>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">まだ出席URLを発行していません。</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- ページ送り --}}
            @include('partials.pagination', ['paginator' => $links])
        </div>
    </div>
</main>
@endsection
@push('scripts')
    @include('teacher.remote-links.partials.copy-script')
@endpush