{{-- 入校証一覧の表の部分。並び替え・ページ送りのときは、ここだけを Ajax で入れ替える --}}
<p class="table-cnt">全{{ $cards->total() }}件</p>

<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの applySort() に渡している列のキー --}}
                {{-- IDm は暗号化して保存しているので、並び替えられない --}}
                <th>IDm</th>
                @include('partials.sort-header', ['key' => 'student', 'label' => '生徒'])
                @include('partials.sort-header', ['key' => 'active', 'label' => '有効かどうか'])
                <th>操作</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($cards as $card)
                <tr>
                    {{-- 持ち主がまだいない入校証もある（入校証をかざして、はじめて登録されたものなど） --}}
                    <td><a href="{{ route('admin.cards.show', $card) }}">{{ $card->idm ?? '読み取れません' }}</a></td>
                    <td>
                        {{-- 持ち主のいない入校証は $card->student が null（以前は ->name を読んで 500 になっていた）。リンク先は持ち主の生徒 --}}
                        @if ($card->student !== null)
                            <a href="{{ route('admin.students.show', $card->student) }}">{{ $card->student->name }}</a>
                        @else
                            持ち主なし
                        @endif
                    </td>
                    <td>{{ $card->is_active ? '有効' : '停止中' }}</td>
                    <td>
                        <a class="edit-button" href="{{ route('admin.cards.edit', $card) }}">編集</a>
                        <form method="POST" action="{{ route('admin.cards.destroy', $card) }}" style="display:inline">
                            @csrf
                            @method('DELETE')
                            <button class="delete-button" type="submit" data-confirm-message="本当に削除しますか？">削除</button>
                        </form>
                    </td>
                </tr>
            @empty
                {{-- 絞り込んで0件のときと、まだ1枚もないときで、文を変える --}}
                <tr><td colspan="4">{{ $filtering ? '条件に当てはまる入校証はありません。' : '入校証が登録されていません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $cards])