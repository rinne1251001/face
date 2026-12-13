{{-- クラスコピーの「ホームルームの教室」の選択（copy-table から使う）
     $name … 送信するときの名前 ／ $selected … 選んでおく教室のID（null なら「未設定」） ／ $classrooms … 教室の一覧 --}}
<select name="{{ $name }}" aria-label="ホームルームの教室">
    <option value="">未設定</option>
    @foreach ($classrooms as $classroom)
        <option value="{{ $classroom->id }}" @selected((int) $selected === $classroom->id)>{{ $classroom->name }}（{{ $classroom->floor_label }}）</option>
    @endforeach
</select>