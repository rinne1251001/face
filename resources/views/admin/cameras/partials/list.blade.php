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
                    <td><a class="edit-button" href="{{ route('admin.cameras.edit', $camera) }}">編集</a></td>
                </tr>
            @empty
                {{-- 絞り込んで0件のときと、まだ1台もないときで、文を変える --}}
                <tr><td colspan="4">{{ $filtering ? '条件に当てはまるカメラはありません。' : 'カメラが登録されていません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $cameras])