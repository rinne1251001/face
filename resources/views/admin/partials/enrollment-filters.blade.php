{{-- 学科・学年・クラスの絞り込み（search-container のフォームの中で使う。コントローラーは FiltersByEnrollment）
     使う変数：$departments・$maxGrade・$classes（選択肢）と、$filters（選んでいる値。['department_id' => 0, 'grade' => 0, 'class_id' => 0]）
     選んだら、ボタンを押さなくてもすぐに絞り込む。$year の年度の在籍で絞り込む --}}
<select name="department_id" aria-label="学科で絞り込む（{{ $year->label }}の在籍）" onchange="this.form.requestSubmit()">
    <button data-placeholder="学科"><selectedcontent></selectedcontent></button>
    <option value="">すべての学科</option>
    @foreach ($departments as $department)
        <option value="{{ $department->id }}" @selected($filters['department_id'] === $department->id)>{{ $department->name }}</option>
    @endforeach
</select>
<select name="grade" aria-label="学年で絞り込む（{{ $year->label }}の在籍）" onchange="this.form.requestSubmit()">
    <button data-placeholder="学年"><selectedcontent></selectedcontent></button>
    <option value="">すべての学年</option>
    @for ($g = 1; $g <= $maxGrade; $g++)
        <option value="{{ $g }}" @selected($filters['grade'] === $g)>{{ $g }}年</option>
    @endfor
</select>
<select name="class_id" aria-label="クラスで絞り込む（{{ $year->label }}の在籍）" onchange="this.form.requestSubmit()">
    <button data-placeholder="クラス"><selectedcontent></selectedcontent></button>
    <option value="">すべてのクラス</option>
    @foreach ($classes as $class)
        <option value="{{ $class->id }}" @selected($filters['class_id'] === $class->id)>{{ $class->name }}</option>
    @endforeach
</select>