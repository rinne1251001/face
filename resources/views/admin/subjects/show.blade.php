@extends('layouts.app')
@section('title', $subject->name . ' - 授業詳細')
@section('content')
    <main class="main">
        <div class="content-wrapper">
            <div class="page-header">
                <h1>{{ $subject->name }}（{{ $subject->academicYear?->year }}年度）</h1>
                <div>
                    <a class="btn" href="{{ route('admin.subjects.edit', $subject) }}">編集</a>
                    <form action="{{ route('admin.subjects.destroy', $subject) }}" method="POST" style="display: inline;">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger" data-confirm-message="本当に削除しますか？">削除</button>
                    </form>
                </div>
            </div>
            <div class="table-container">
                <table>
                    <tr>
                        <th>年度</th>
                        <td>{{ $subject->academicYear?->year }}年度</td>
                    </tr>
                    <tr>
                        <th>時限</th>
                        <td>
                            {{ $subject->schedule_label }}
                            {{-- 年度の途中で時間割を変えた授業：いつからか と、前の時間割（過去の日の出欠は、その日の時間割で数える） --}}
                            @if (($timetableHistory['past'] ?? []) !== [])
                                （{{ \Illuminate\Support\Carbon::parse($timetableHistory['since'])->format('Y/m/d') }}から）
                                <br><small>前の時間割：{{ collect($timetableHistory['past'])->map(fn ($past) => "{$past['label']}（{$past['until']}まで）")->implode(' → ') }}</small>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>授業名</th>
                        <td>{{ $subject->name }}</td>
                    </tr>
                    <tr>
                        <th>学年</th>
                        <td>{{ $subject->grade }}年</td>
                    </tr>
                    <tr>
                        <th>担当教師</th>
                        <td>
                            @forelse ($subject->teachers as $teacher)
                                {{ $teacher->name }}@if (! $loop->last)、@endif
                            @empty
                                未設定
                            @endforelse
                        </td>
                    </tr>
                    <tr>
                        <th>生徒数</th>
                        <td>{{ $subject->students_count ?? $subject->students->count() }}人</td>
                    </tr>
                    <tr>
                        <th>期間</th>
                        <td>{{ $subject->start_date?->format('Y年n月j日') }} - {{ $subject->end_date?->format('Y年n月j日') }}</td>
                    </tr>
                </table>
            </div>

            <hr>

            {{-- 受講生（学科・学年・クラス・出席番号は、授業の年度の在籍の値。教室は、教室のカメラで受け付ける教室） --}}
            <div class="table-container">
                <table>
                    <thead>
                        <tr>
                            <th>名前</th>
                            <th>教室</th>
                            <th>学科</th>
                            <th>学年</th>
                            <th>クラス</th>
                            <th>出席番号</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($enrollments as $enrollment)
                            <tr>
                                <td><a href="{{ route('admin.students.show', [$enrollment->student, 'year' => $subject->academicYear->year]) }}">{{ $enrollment->student->name }}</a></td>
                                <td>
                                    {{-- 曜日で教室が違うときは、教室ごとに1行（LessonPlaces::forTakers()） --}}
                                    @foreach ($roomsOf($enrollment) as $room)
                                        <div>{{ $room }}</div>
                                    @endforeach
                                </td>
                                <td>{{ $enrollment->department->name }}</td>
                                <td>{{ $enrollment->grade }}年</td>
                                <td>{{ $enrollment->schoolClass?->name ?? '未定' }}</td>
                                <td>{{ $enrollment->attend_number ?? '未定' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6">この授業には、まだ受講生がいません。</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

        </div>
    </main>
@endsection