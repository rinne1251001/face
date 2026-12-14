{{-- クラス一覧の表の部分。並び替えのときは、ここだけを Ajax で入れ替える --}}
<p class="table-cnt">全{{ $classes->total() }}件</p>
<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの sortColumns() のキー --}}
                @include('partials.sort-header', ['key' => 'name', 'label' => 'クラス名'])
                @include('partials.sort-header', ['key' => 'grade', 'label' => '学年'])
                @include('partials.sort-header', ['key' => 'students', 'label' => '生徒数'])
                <th>受け持ちの教師</th>
                <th>操作</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($classes as $schoolClass)
                <tr>
                    <td><a href="{{ route('admin.classes.show', $schoolClass) }}">{{ $schoolClass->name }}</a></td>
                    <td>{{ $schoolClass->grade }}年</td>
                    <td>{{ $schoolClass->students_count }} 人</td>
                    <td>
                        @forelse ($schoolClass->teachers as $teacher)
                            {{ $teacher->name }}@if (! $loop->last)、@endif
                        @empty
                            なし
                        @endforelse
                    </td>
                    <td>
                        {{-- 読み取り専用の年度では、見るだけ（削除のボタンも出さない） --}}
                        <a class="edit-button" href="{{ route('admin.classes.edit', $schoolClass) }}" class="btn-edit">{{ $year->isEditable() ? '編集' : '詳細' }}</a>
                        @if ($year->isEditable())
                            <form method="POST" action="{{ route('admin.classes.destroy', $schoolClass) }}" style="display:inline;">
                                @csrf
                                @method('DELETE')
                                <button class="delete-button">削除</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">{{ $filtering ? '条件に合うクラスがありません。' : 'クラスが登録されていません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $classes])