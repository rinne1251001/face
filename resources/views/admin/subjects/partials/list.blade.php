{{-- 授業一覧の表の部分。並び替えのときは、ここだけを Ajax で入れ替える --}}
<p class="table-cnt">全{{ $subjects->total() }}件</p>
<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの sortColumns() のキー --}}
                @include('partials.sort-header', ['key' => 'term', 'label' => '期間'])
                @include('partials.sort-header', ['key' => 'schedule', 'label' => '時限'])
                @include('partials.sort-header', ['key' => 'name', 'label' => '授業名'])
                @include('partials.sort-header', ['key' => 'class', 'label' => 'クラス'])
                @include('partials.sort-header', ['key' => 'students', 'label' => '受講生徒数'])
                @include('partials.sort-header', ['key' => 'teacher', 'label' => '担当の教師'])
                <th scope="col">操作</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($subjects as $subject)
                <tr>
                    <td>{{ $subject->term_label }}</td>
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
                                <a class="edit-button" href="{{ route('admin.subjects.edit', $subject) }}">編集</a>
                                <form method="POST" action="{{ route('admin.subjects.destroy', $subject) }}" class="inline"
                                    onsubmit="return confirm('この授業を削除しますか？受講・担当の設定も外れます。')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="delete-button">削除</button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                {{-- 絞り込んで0件のときと、まだ1つも登録していないときで、文を変える --}}
                <tr><td colspan="7">{{ $filtering ? '条件に当てはまる授業はありません。' : '授業が登録されていません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $subjects])