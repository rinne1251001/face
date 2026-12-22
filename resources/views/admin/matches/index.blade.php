@extends('layouts.app')
@section('title', '照合')
@push('styles')
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&icon_names=search" />
@endpush
@section('content')
<main class="main">
    <div class="content-wrapper">
        <div class="page-header">
            <h1>照合ログ一覧（{{ $year->label }}）</h1>
        </div>

        <div class="index-container">

            <div class="search-wrapper">
                <div class="year-container">
                    @include('admin.partials.year-switch', ['year' => $year])
                    @include('admin.partials.year-lock-notice', ['year' => $year])
                </div>

                {{-- 検索フォーム。名前・学籍番号などが URL（アクセスログ・ブラウザの履歴）に残らないように、POST で送る
                     検索の文字はセッションに置き、一覧の URL にはキーだけを付ける（Admin\SearchController） --}}
                <form class="search-container" method="POST" action="{{ route('admin.searches.store', 'matches') }}" role="search">
                    @csrf
                    <div class="search-row">
                        <input type="search" name="q" value="{{ $q }}" maxlength="{{ \App\Support\SearchTerms::MAX_LENGTH }}" placeholder="名前・学籍番号・出席番号・クラスで検索..." aria-label="照合した生徒を検索">
                        <button aria-label="検索"><span class="material-symbols-outlined">search</span></button>
                    </div>
                    <div class="filter-selects">
                        {{-- 選んだら、ボタンを押さなくてもすぐに絞り込む（学科・学年・クラスは、いちばん近かった生徒の、選んでいる年度の在籍で絞り込む） --}}
                        <select name="department_id" aria-label="学科で絞り込む" data-submit-on-change>
                            <button data-placeholder="学科で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての学科</option>
                            @foreach ($departments as $department)
                                <option value="{{ $department->id }}" @selected($departmentId === $department->id)>{{ $department->name }}</option>
                            @endforeach
                        </select>
                        <select name="grade" aria-label="学年で絞り込む" data-submit-on-change>
                            <button data-placeholder="学年で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての学年</option>
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}" @selected($grade === $g)>{{ $g }}年</option>
                            @endfor
                        </select>
                        <select name="class_id" aria-label="クラスで絞り込む" data-submit-on-change>
                            <button data-placeholder="クラスで絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべてのクラス</option>
                            @foreach ($classes as $class)
                                <option value="{{ $class->id }}" @selected($classId === $class->id)>{{ $class->name }}</option>
                            @endforeach
                        </select>
                        {{-- 生徒の選択肢は、学科・学年・クラスを選んでいたら、その生徒だけ（フリガナ順） --}}
                        <select name="student_id" aria-label="生徒で絞り込む" data-submit-on-change>
                            <button data-placeholder="生徒で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての生徒</option>
                            @foreach ($students as $student)
                                <option value="{{ $student->id }}" @selected($studentId === $student->id)>{{ $student->name }}（{{ $student->student_number }}）</option>
                            @endforeach
                        </select>
                        {{-- 授業・照合方法は、その照合で記録した出席で絞り込む（出席を記録しなかった照合は出ない） --}}
                        <select name="subject_id" aria-label="授業で絞り込む" data-submit-on-change>
                            <button data-placeholder="授業で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての授業</option>
                            @foreach ($subjects as $subject)
                                <option value="{{ $subject->id }}" @selected($subjectId === $subject->id)>{{ $subject->name }}（{{ $subject->schedule_label }}）</option>
                            @endforeach
                        </select>
                        <select name="method" aria-label="照合方法で絞り込む" data-submit-on-change>
                            <button data-placeholder="照合方法で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての照合方法</option>
                            @foreach ($methods as $value => $label)
                                <option value="{{ $value }}" @selected($method === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <select name="teacher_id" aria-label="教師で絞り込む" data-submit-on-change>
                            <button data-placeholder="教師で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての教師</option>
                            @foreach ($teachers as $teacher)
                                <option value="{{ $teacher->id }}" @selected($teacherId === $teacher->id)>{{ $teacher->name }}</option>
                            @endforeach
                        </select>
                        <select name="camera_id" aria-label="カメラで絞り込む" data-submit-on-change>
                            <button data-placeholder="カメラで絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべてのカメラ</option>
                            @foreach ($cameras as $camera)
                                <option value="{{ $camera->id }}" @selected($cameraId === $camera->id)>{{ $camera->classroom->name ?? '教室' }}のカメラ</option>
                            @endforeach
                        </select>
                        <select name="result" aria-label="結果で絞り込む" data-submit-on-change>
                            <button data-placeholder="結果で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての結果</option>
                            @foreach ($results as $value => $label)
                                <option value="{{ $value }}" @selected($result === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <select name="similarity" aria-label="類似度で絞り込む" data-submit-on-change>
                            <button data-placeholder="類似度で絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべての類似度</option>
                            @foreach ($similarityRanges as $value => $range)
                                <option value="{{ $value }}" @selected($similarity === $value)>{{ $range['label'] }}</option>
                            @endforeach
                        </select>
                        {{-- margin … いちばん近い生徒と、2番目に近い生徒の類似度の差（小さいほど、ほかの生徒とまぎらわしい） --}}
                        <select name="margin" aria-label="marginで絞り込む" data-submit-on-change>
                            <button data-placeholder="marginで絞り込む"><selectedcontent></selectedcontent></button>
                            <option value="">すべてのmargin</option>
                            @foreach ($marginRanges as $value => $range)
                                <option value="{{ $value }}" @selected($margin === $value)>{{ $range['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- 検索しても、いまの年度・並び順のままにする（data-sync-query：並び替えたときに ajax-list.js が値を書き換える） --}}
                    <input type="hidden" name="year" value="{{ $year->year }}">
                    <input type="hidden" name="sort" value="{{ $sort }}" data-sync-query>
                    <input type="hidden" name="direction" value="{{ $direction }}" data-sync-query>
                    {{-- 絞り込んでいるときだけ出す（年度はそのまま） --}}
                    @if ($filtering)
                        <a class="clear-link" href="{{ route('admin.matches.index', ['year' => $year->year]) }}">クリア</a>
                    @endif
                </form>
            </div>

            {{-- data-ajax-list：この中の data-ajax が付いたリンク（並び替え・ページ送り）を押すと、リロードせずにここだけ入れ替わる --}}
            <div data-ajax-list>
                @include('admin.matches.partials.list')
            </div>
        </div>

    </div>
</main>
@endsection
@push('scripts')
    @vite('resources/js/ajax-list.js')
@endpush