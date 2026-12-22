{{-- 生徒一覧の表の部分。並び替え・ページ送りのときは、ここだけを Ajax で入れ替える
     クラス・出席番号・学年は、選んでいる年度（$year）の在籍の値 --}}

<p class="table-cnt">全{{ $students->total() }}件</p>


<div class="table-container">
    <table>
        <thead>
            <tr>
                {{-- 並び替えを増やすときは、<th> をこの形に変えて、コントローラーの sortColumns() に1行足す --}}
                @include('partials.sort-header', ['key' => 'student_number', 'label' => '学籍番号'])
                @include('partials.sort-header', ['key' => 'name', 'label' => '名前'])
                @include('partials.sort-header', ['key' => 'grade', 'label' => '学年'])
                @include('partials.sort-header', ['key' => 'class', 'label' => 'クラス'])
                @include('partials.sort-header', ['key' => 'attend_number', 'label' => '出席番号'])
                <th>状態</th>
                <th>顔写真</th>
                <th>操作</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($students as $student)
                {{-- この年度の在籍（一覧の生徒は、必ずこの年度に在籍している） --}}
                @php $enrollment = $student->enrollmentFor($year); @endphp
                <tr>
                    <td>{{ $student->student_number }}</td>
                    <td><a href="{{ route('admin.students.show', [$student, 'year' => $year->year]) }}">{{ $student->name }}</a></td>
                    <td>{{ $enrollment->grade }}年</td>
                    <td>{{ $enrollment->schoolClass?->name ?? '未定' }}</td>
                    <td>{{ $enrollment->attend_number ?? '未定' }}</td>
                    <td>
                        <span class="badge-status {{ $student->is_active ? 'active' : 'inactive' }}">{{ $student->is_active ? '有効' : '停止中' }}</span>
                        {{-- 年度が終わる前に年度更新をした、卒業・退学する生徒：いつまで有効か --}}
                        @if ($student->activeUntil() !== null)
                            <span class="muted">（{{ $student->activeUntil()->format('n/j') }}まで）</span>
                        @endif
                        {{-- 今日、休学中・退学済みなら、その印も出す --}}
                        @foreach ($student->leaves as $leave)
                            <span class="badge-status inactive">{{ $leave->isWithdrawal() ? '退学' : '休学中' }}</span>
                        @endforeach
                    </td>
                    <td>
                        @if ($student->face_samples_count > 0)
                            {{ $student->face_samples_count }}枚
                        @else
                            <span class="badge-status inactive">未登録</span>
                        @endif
                    </td>
                    <td>
                        <div class="action-links">
                            {{-- 読み取り専用の年度では、見るだけの画面になる --}}
                            <a class="edit-button" href="{{ route('admin.students.edit', [$student, 'year' => $year->year]) }}" class="btn-action">{{ $year->isEditable() ? '編集' : '詳細' }}</a>
                            <a class="edit-button" href="{{ route('admin.faces.create', $student) }}">顔を登録</a>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">該当する生徒はいません。</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- ページ送り（1 2 [3] 4 5 … 9）。中身は partials/pagination.blade.php --}}
@include('partials.pagination', ['paginator' => $students])