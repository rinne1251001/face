@extends('layouts.app')
@section('title', $schoolClass->name)
@push('styles')
<style>
    hr {
        color: var(--color-main);
        margin-block: 70px;
    }
    .table-container td {
        white-space: nowrap;
    }

    .schedule-list {
        width: clamp(100px, 100%, 600px);
        margin-top: 20px;
    }
    .schedule-list li {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 6px 0;
        border-bottom: 1px solid var(--color-sub);
    }
</style>
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>{{ $schoolClass->name }}</h1>
            <div>
                <a class="btn" href="{{ route('admin.classes.edit', $schoolClass) }}">編集</a>
                <form action="{{ route('admin.classes.destroy', $schoolClass) }}" method="POST" style="display: inline;">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-danger" onclick="return confirm('本当に削除しますか？')">削除</button>
    </form>
                <a class="btn" href="{{ route('admin.classes.index', ['year' => $academicYear->year]) }}">← クラス一覧に戻る</a>
            </div>
        </div>

        <div class="table-container">
            <table border="1">
                <tr>
                    <th>年度</th>
                    <td>{{ $academicYear->label }}</td>
                </tr>
                <tr>
                    <th>クラス名</th>
                    <td>{{ $schoolClass->name }}</td>
                </tr>
                <tr>
                    <th>学年</th>
                    <td>{{ $schoolClass->grade }}年</td>
                </tr>
                <tr>
                    <th>学科</th>
                    <td>{{ $departments->map(fn ($department) => "{$department['name']}（{$department['count']}人）")->join('、') ?: '－' }}</td>
                </tr>
                <tr>
                    <th>教室</th>
                    <td>{{ $classroom?->name ?? '未設定' }}</td>
                </tr>
                <tr>
                    <th>担任</th>
                    <td>{{ $teachers->pluck('name')->join('、') ?: '未設定' }}</td>
                </tr>
                <tr>
                    <th>人数</th>
                    <td>{{ $enrollments->count() }}人</td>
                </tr>
            </table>
        </div>

        <hr>

        <div class="table-container">
            <table>
                <thead>
                    <tr><th>出席番号</th><th>学籍番号</th><th>名前</th><th>学科</th><th>在籍年数</th></tr>
                </thead>
                <tbody>
                    @forelse ($enrollments as $enrollment)
                        <tr>
                            <td>{{ $enrollment->attend_number ?? '未定' }}</td>
                            <td>{{ $enrollment->student->student_number }}</td>
                            <td><a href="{{ route('admin.students.show', [$enrollment->student, 'year' => $academicYear->year]) }}">{{ $enrollment->student->name }}</a></td>
                            <td>{{ $enrollment->department->name }}</td>
                            <td>{{ $enrollment->student->years_count }}年</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">このクラスには、まだ生徒がいません。</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <hr>

        {{-- クラスとして受ける授業（祝日・休校・振替・変則授業・このクラスの授業変更を反映） --}}
        {{-- 週を移ったあとも、ページの上に戻らずにカレンダーの位置を表示する（#calendar）
             カレンダーで選べる日は、このクラスの年度のあいだだけ（minDate・maxDate） --}}
        <div id="calendar">
            @include('partials.week-calendar', [
                'week' => ['days' => $days, 'grid' => $grid, 'lastPeriod' => $lastPeriod],
                'anchor' => 'calendar',
                'weekUrl' => fn (string $date): string => route('admin.classes.show', [$schoolClass, 'date' => $date]),
                'subjectUrl' => fn (int $id): string => route('admin.subjects.show', $id),
                'minDate' => $academicYear->start_date->toDateString(),
                'maxDate' => $academicYear->end_date->toDateString(),
                'weekFormat' => 'Y年n月j日',
            ])
        </div>
    </div>
</main>
@endsection