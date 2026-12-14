{{-- 学科の一覧の表の部分。並び替えのときは、ここだけを Ajax で入れ替える --}}
<p class="table-cnt">全{{ $departments->count() }}件</p>
<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの applySort() に渡している列のキー --}}
                @include('partials.sort-header', ['key' => 'name', 'label' => '学科名'])
                @include('partials.sort-header', ['key' => 'years', 'label' => '修業年限'])
                @include('partials.sort-header', ['key' => 'students', 'label' => '生徒数（卒業生を含む）'])
                <th>操作</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($departments as $department)
                <tr>
                    <td><a href="{{ route('admin.departments.show', $department) }}" class="department-name">{{ $department->name }}</a></td>
                    <td>{{ $department->years }}年</td>
                    <td>{{ $department->students_count }}人</td>
                    <td>
                        <a class="edit-button" href="{{ route('admin.departments.edit', $department) }}">編集</a>
                        {{-- 生徒がいる学科は削除できないので、ボタンも出さない --}}
                        @if ($department->students_count === 0)
                            <form method="POST" action="{{ route('admin.departments.destroy', $department) }}" style="display: inline"
                                onsubmit="return confirm('この学科を削除しますか？')">
                                @csrf
                                @method('DELETE')
                                <button class="delete-button">削除</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">学科が登録されていません。</td></tr>
            @endforelse
        </tbody>
    </table>
</div>