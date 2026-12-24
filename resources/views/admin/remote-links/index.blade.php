@extends('layouts.app')
@section('title', '出席URLの回数制限')
@push('styles')
<style nonce="{{ Vite::cspNonce() }}">
    .relief-note {
        margin-bottom: 16px;
        line-height: 1.8;
    }
</style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>出席URLの回数制限</h1>
        </div>

        <p class="relief-note">
            出席URLで「混み合っています」と出て、生徒が受け付けられないときに使います（前に出席URLで出席できたブラウザは、別に数えているので止まりません）。<br>
            「緩める」を押すと、それまでに数えた回数をなかったことにして、{{ $minutes }}分間だけ、同じ接続元から送れる回数を{{ $multiplier }}倍にします。時間がたつと、自動でもとに戻ります。<br>
            緩めている間は、キーワードを試し続けることへの守りが弱くなるので、受付が落ち着いたら「もとに戻す」を押してください。
        </p>

        {{-- 今日の出席URLだけ（受付時間は、その日の中だけのため）。URL とキーワードは、先生の画面だけに出す --}}
        <p class="table-cnt">今日の出席URL：{{ $links->count() }}件</p>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>授業名</th>
                        <th>時限と受付時間</th>
                        <th>発行した先生</th>
                        <th>回数制限</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($links as $link)
                        @php($until = $reliefs[$link->id])
                        <tr>
                            <td>{{ $link->subject?->name }}</td>
                            <td>{{ $link->period }}限 {{ $link->timeLabel() }}{{ $link->window()->isOpenAt($now) ? '（受付中）' : '' }}</td>
                            <td>{{ $link->teacher?->name }}</td>
                            <td>{{ $until === null ? 'ふだんどおり' : $until->format('G:i').'まで緩めています' }}</td>
                            <td>
                                <div style="display: flex; gap: 5px;">
                                    <form method="POST" action="{{ route('admin.remote-links.relief.store', $link) }}">
                                        @csrf
                                        <button class="edit-button">{{ $until === null ? '緩める' : '延長する' }}</button>
                                    </form>
                                    @if ($until !== null)
                                        <form method="POST" action="{{ route('admin.remote-links.relief.destroy', $link) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button class="delete-button">もとに戻す</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5">今日の出席URLはありません。</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</main>
@endsection