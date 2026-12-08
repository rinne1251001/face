@extends('layouts.app')
@section('title', '授業一覧')
@section('content')
<main class="main">
    <div class="content-wrapper">
            {{ $subjects->count() }}件

            @foreach($subjects as $subject)
                <a href="{{ route('teacher.subjects.show', $subject) }}">{{ $subject->name }}</a>
            @endforeach
    </div>
</main>
@endsection