@extends('layouts.app')
@section('title', $student->name . ' - 生徒詳細')
@push('styles')
<style>
    .face-container {
        display: flex;
        flex-wrap: wrap;
        gap: 5px;
        margin-top: 20px;
    }
    .face-container img {
        width: 100px;
        height: 100px;
        object-fit: cover;
        background-color: var(--color-sub);
        border: 2px solid transparent;
        display: block;
    }

    hr {
        color: var(--color-main);
        margin-block: 70px;
    }
</style>
@endpush
@section('content')
    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>{{ $student->name }}</h1>
                <div>
                    {{-- 表示している年度の在籍を編集する --}}
                    <a class="btn" href="{{ route('admin.students.edit', [$student, 'year' => $academicYear?->year]) }}">編集</a>
                    <form action="{{ route('admin.students.destroy', [$student, 'year' => $academicYear?->year]) }}" method="POST" style="display: inline;">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger" onclick="return confirm('削除してもよろしいですか？')">削除</button>
                    </form>
                </div>
            </div>
            <div class="table-container">
                <table>
                    <tr>
                        <th>学籍番号</th>
                        <td>{{ $student->student_number }}</td>
                    </tr>
                    <tr>
                        <th>名前</th>
                        <td>{{ $student->name }}</td>
                    </tr>
                    <tr>
                        <th>学科</th>
                        <td>{{ $enrollment?->department?->name ?? '未設定' }}</td>
                    </tr>
                    <tr>
                        <th>学年</th>
                        <td>{{ $enrollment ? $enrollment->grade . '年' : '未設定' }}</td>
                    </tr>
                    <tr>
                        <th>クラス</th>
                        <td>{{ $enrollment?->schoolClass?->name ?? '未定' }}</td>
                    </tr>
                    <tr>
                        <th>クラス担任</th>
                        <td>
                            {{-- クラスが未定なら担任も未定。クラスはあっても担任がいなければ未設定 --}}
                            @if ($enrollment?->schoolClass)
                                {{ $enrollment->schoolClass->teachers->pluck('name')->join('、') ?: '未設定' }}
                            @else
                                未定
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>出席番号</th>
                        <td>{{ $enrollment?->attend_number ? $enrollment->attend_number . '番' : '未定' }}</td>
                    </tr>
                    {{-- 休学・退学（年度の途中）。登録・取り消しは編集画面の下から --}}
                    <tr>
                        <th>休学・退学</th>
                        <td>
                            @forelse ($student->leaves as $leave)
                                {{ $leave->typeLabel() }}：{{ $leave->periodLabel() }}@if ($leave->note)（{{ $leave->note }}）@endif<br>
                            @empty
                                なし
                            @endforelse
                        </td>
                    </tr>
                </table>
            </div>

            {{-- 顔写真（押すと、顔写真の追加・削除の画面へ） --}}
            <div class="face-container">
                @forelse ($faceSamples as $sample)
                    <a href="{{ route('admin.faces.create', $student) }}" title="{{ $sample->created_at?->format('Y/n/j') }}に登録">
                        <img src="{{ route('admin.faces.image', $sample) }}" alt="{{ $student->name }}の顔写真" loading="lazy">
                    </a>
                @empty
                    <p>顔写真は登録されていません。<a href="{{ route('admin.faces.create', $student) }}">顔写真を登録する</a></p>
                @endforelse
            </div>

            <hr>

            {{-- 受講している授業の1週間のカレンダー（表示している年度。祝日・休校・振替・変則授業・クラスの授業変更を反映）
                 週を移ったあとも、ページの上に戻らずにカレンダーの位置を表示する（#calendar）
                 カレンダーで選べる日は、その年度のあいだだけ（minDate・maxDate）。年度（year）は付けたまま週を移る --}}
            @if ($week)
                <div id="calendar">
                    @include('partials.week-calendar', [
                        'week' => $week,
                        'anchor' => 'calendar',
                        'weekUrl' => fn (string $date): string => route('admin.students.show', [$student, 'year' => $academicYear->year, 'date' => $date]),
                        'subjectUrl' => fn (int $id): string => route('admin.subjects.show', $id),
                        'minDate' => $academicYear->start_date->toDateString(),
                        'maxDate' => $academicYear->end_date->toDateString(),
                        'weekFormat' => 'Y年n月j日',
                    ])
                </div>

                <hr>
            @endif

            {{-- 在籍の履歴（新しい年度が上） --}}
            <div>
                <div class="table-container">
                    <table>
                        <thead>
                            <tr><th>年度</th><th>学年</th><th>学科</th><th>クラス</th><th>クラス担任</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($enrollments as $history)
                                <tr>
                                    <td>{{ $history->academicYear->label }}</td>
                                    <td>{{ $history->grade }}年</td>
                                    {{-- 学科は年度ごと（転科した生徒は、転科した年度から変わる） --}}
                                    <td>{{ $history->department->name }}</td>
                                    <td>{{ $history->schoolClass?->name ?? '未定' }}</td>
                                    <td>
                                        @if ($history->schoolClass)
                                            {{ $history->schoolClass->teachers->pluck('name')->join('、') ?: '未設定' }}
                                        @else
                                            未定
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5">在籍の記録がありません。</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </main>
@endsection