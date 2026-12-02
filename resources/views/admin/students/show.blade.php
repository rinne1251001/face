@php
    $yearParam = request()->query('year');
    $year = $yearParam
        ? \App\Models\AcademicYear::where('year', $yearParam)->first()
        : \App\Models\AcademicYear::current();

    $enrollment = $year
        ? $student->enrollments()->with('schoolClass')->where('academic_year_id', $year->id)->first()
        : null;

    if (! $enrollment) {
        $enrollment = $student->enrollments()
            ->with('schoolClass')
            ->join('academic_years', 'enrollments.academic_year_id', '=', 'academic_years.id')
            ->orderByDesc('academic_years.year')
            ->select('enrollments.*')
            ->first();
    }
@endphp

@extends('layouts.app')
@section('title', $student->name . ' - 生徒詳細')
@section('content')
    <main class="main">
        <div class="content-wrapper">

            <div class="page-header">
                <h1>{{ $student->name }}</h1>
            </div>
            <table class="table-container">
                <tr>
                    <th>学籍番号</th>
                    <td>{{ $student->student_number }}</td>
                </tr>
                <tr>
                    <th>名前</th>
                    <td>{{ $student->name }}</td>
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
                    <th>出席番号</th>
                    <td>{{ $enrollment?->attend_number ? $enrollment->attend_number . '番' : '未定' }}</td>
                </tr>
            </table>
        </div>
    </main>
@endsection