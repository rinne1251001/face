{{-- 教師一覧の表の部分。並び替えのときは、ここだけを Ajax で入れ替える
     受け持ちクラス・担当授業は、選んでいる年度（$year）の分 --}}
    
<p class="table-cnt">全{{ $teachers->total() }}件</p>
<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの sortColumns() のキー --}}
                @include('partials.sort-header', ['key' => 'name', 'label' => '教師'])
                @include('partials.sort-header', ['key' => 'login_id', 'label' => 'ログインID'])
                @include('partials.sort-header', ['key' => 'class', 'label' => "担当クラス"])
                {{-- 担当授業は「担当している授業の数」で並べる --}}
                @include('partials.sort-header', ['key' => 'subjects', 'label' => "担当授業（{$year->label}）"])
                <th>操作</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($teachers as $teacher)
                <tr>
                    <td>
                        <div>
                            <span class="name"><a href="{{ route('admin.teachers.show', $teacher) }}">{{ $teacher->name }}</a></span>
                            <span class="subtext">{{ $teacher->can_login ? 'ログイン可' : 'ログイン不可' }}</span>
                        </div>
                    </td>
                    <td>{{ $teacher->login_id }}</td>
                    <td>
                        <div class="tags">
                            @forelse ($teacher->schoolClasses as $schoolClass)
                                <span class="tag">{{ $schoolClass->name }}</span>
                            @empty
                                <span>なし</span>
                            @endforelse
                        </div>
                    </td>
                    <td>
                        @forelse ($teacher->subjects as $subject)
                            <div>
                                <span class="name"><a href="{{ route('admin.subjects.show', $subject ) }}">{{ $subject->name }}</a></span>
                                <span class="subtext">{{ $subject->schedule_label }}</span>
                            </div>
                        @empty
                            未設定
                        @endforelse
                    </td>
                    <td>
                        <div class="actions">
                            <a class="btn-action" href="{{ route('admin.teachers.show', [$teacher, 'year' => $year->year]) }}">詳細</a>
                            <a class="btn-action" href="{{ route('admin.teachers.edit', [$teacher, 'year' => $year->year]) }}">編集</a>
                            <form method="POST" action="{{ route('admin.teachers.destroy', $teacher) }}" onsubmit="return confirm('この教師を削除しますか？')">
                                @csrf
                                @method('DELETE')
                                <button class="btn-action btn-action--delete">削除</button>
                            </form>
                        </div>
                    </td>
                </tr>
            @empty
                {{-- 絞り込んで0件のときと、まだ1人も登録していないときで、文を変える --}}
                <tr><td colspan="5">{{ $filtering ? '条件に当てはまる教師はいません。' : '教師が登録されていません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り --}}
@include('partials.pagination', ['paginator' => $teachers])