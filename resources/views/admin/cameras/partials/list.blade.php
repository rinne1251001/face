{{-- カメラ一覧の表の部分。並び替えのときは、ここだけを Ajax で入れ替える --}}
<p class="table-cnt">全{{ $cameras->total() }}件</p>
<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの applySort() に渡している列のキー --}}
                @include('partials.sort-header', ['key' => 'classroom', 'label' => '教室'])
                @include('partials.sort-header', ['key' => 'login_id', 'label' => 'ログインID'])
                @include('partials.sort-header', ['key' => 'can_login', 'label' => 'ログイン可否'])
                @include('partials.sort-header', ['key' => 'last_seen', 'label' => '最後の通信'])
                <th>未送信</th>
                <th>編集</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($cameras as $camera)
                <tr>
                    <td>
                        <a href="{{ route('admin.cameras.show', $camera) }}">
                            {{ $camera->classroom->name }}
                        </a>
                    </td>
                    <td>{{ $camera->login_id }}</td>
                    <td>{{ $camera->can_login ? 'ログインできる' : 'ログイン不可' }}</td>
                    {{-- 教室のパソコンが、最後に通信した日時と、そのとき端末にたまっていた受付（Camera::markSeen()） --}}
                    <td>{{ $camera->last_seen_at?->format('Y/m/d H:i') ?? '—' }}</td>
                    <td>{{ $camera->pending_count === null ? '—' : "{$camera->pending_count}件" }}</td>
                    <td><a class="edit-button" href="{{ route('admin.cameras.edit', $camera) }}">編集</a></td>
                </tr>
            @empty
                {{-- 絞り込んで0件のときと、まだ1台もないときで、文を変える --}}
                <tr><td colspan="6">{{ $filtering ? '条件に当てはまるカメラはありません。' : 'カメラが登録されていません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $cameras])