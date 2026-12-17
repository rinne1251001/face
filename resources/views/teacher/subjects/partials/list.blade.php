{{-- 担当授業一覧の表の部分。並び替えのときは、ここだけを Ajax で入れ替える --}}
<p class="table-cnt">全{{ $subjects->count() }}件</p>

<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- key はコントローラーの applySort() に渡している列のキー --}}
                @include('partials.sort-header', ['key' => 'name', 'label' => '授業名'])
                @include('partials.sort-header', ['key' => 'term', 'label' => '期間'])
                @include('partials.sort-header', ['key' => 'schedule', 'label' => '時限'])
                @include('partials.sort-header', ['key' => 'classroom', 'label' => '教室'])
                @include('partials.sort-header', ['key' => 'students', 'label' => '生徒数'])
            </tr>
        </thead>
        <tbody>
            @forelse ($subjects as $subject)
                <tr>
                    <td>
                        <a href="{{ route('teacher.subjects.show', $subject) }}">{{ $subject->name }}</a>
                        {{-- クラスを選んでいる授業は、クラス名も出す --}}
                        @if ($subject->schoolClasses->isNotEmpty())
                            <br><span class="subtext">{{ $subject->schoolClasses->pluck('name')->implode('・') }}</span>
                        @endif
                    </td>
                    <td>{{ $subject->term_label }}</td>
                    <td>{{ $subject->schedule_label }}</td>
                    {{-- 曜日ごとに登録した教室（同じ教室は1回だけ。教室名の順） --}}
                    <td>{{ $subject->schedules->flatMap->rooms->pluck('classroom.name')->filter()->unique()->sort()->implode('・') ?: '—' }}</td>
                    <td>{{ $subject->students_count }}人</td>
                </tr>
            @empty
                {{-- 絞り込んで0件のときと、担当の授業がないときで、文を変える --}}
                <tr><td colspan="5">{{ $filtering ? '条件に当てはまる授業はありません。' : '担当の授業はありません。' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>