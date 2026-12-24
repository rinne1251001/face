{{-- 年度更新の「クラスコピー」「授業コピー」の表（どちらも同じ形なので共通にしている）
     $field … 送信するときの名前（'classes' か 'subjects'）
     $label … 名前の列の見出し
     $rows  … 最初から出しておく行（['copy' => 1, 'name' => '1T1', 'grade' => 1, 'classroom_id' => 3] の配列）
               授業の行の rooms_by_class（クラスごとの時間割にするか）は、欄を出さずに、コピー元の値をそのまま送る
     $classrooms … 教室の一覧を渡したときだけ「ホームルームの教室」の列を出す（クラスコピー。授業コピーでは null を渡す） --}}
@php
    $classrooms ??= null;
    $columns = $classrooms === null ? 3 : 4; // 予備の行の「追加」ボタンは、全部の列にまたがる
@endphp
<div class="table-container no-border">
    <table data-copy-table="{{ $field }}">
        <thead>
            <tr><th>コピー</th><th>{{ $label }}</th><th>学年</th>@if ($classrooms !== null)<th>ホームルームの教室</th>@endif</tr>
        </thead>
        <tbody>
            @foreach ($rows as $i => $row)
                <tr>
                    <td>
                        {{-- added … この行は送信の対象（予備の行と区別するための印） --}}
                        <input type="hidden" name="{{ $field }}[{{ $i }}][added]" value="1">
                        @isset($row['rooms_by_class'])
                            <input type="hidden" name="{{ $field }}[{{ $i }}][rooms_by_class]" value="{{ (int) $row['rooms_by_class'] }}">
                        @endisset
                        <label class="checkbox">
                            <input type="checkbox" name="{{ $field }}[{{ $i }}][copy]" value="1" @checked(! empty($row['copy'])) aria-label="コピーする">
                            <svg><use href="#check" /></svg>
                        </label>
                    </td>
                    <td>
                        <input type="text" name="{{ $field }}[{{ $i }}][name]" value="{{ $row['name'] ?? '' }}" maxlength="{{ $maxLength }}" aria-label="{{ $label }}">
                    </td>
                    <td>
                        <select name="{{ $field }}[{{ $i }}][grade]" aria-label="学年">
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}" @selected((int) ($row['grade'] ?? 1) === $g)>{{ $g }}年</option>
                            @endfor
                        </select>
                    </td>
                    @if ($classrooms !== null)
                        <td>
                            @include('admin.years.partials.classroom-select', [
                                'name' => "{$field}[{$i}][classroom_id]",
                                'selected' => $row['classroom_id'] ?? null,
                            ])
                        </td>
                    @endif
                </tr>
            @endforeach

            {{-- 予備の行（「追加」を押した行だけ、added が送信されて登録の対象になる） --}}
            @for ($i = count($rows); $i < count($rows) + 10; $i++)
                <tr class="add-row">
                    <td class="add-cell" colspan="{{ $columns }}">
                        <label class="add-btn"><input type="checkbox" class="add-toggle" name="{{ $field }}[{{ $i }}][added]" value="1">追加</label>
                    </td>
                    <td>
                        <input type="checkbox" name="{{ $field }}[{{ $i }}][copy]" value="1" checked aria-label="登録する">
                    </td>
                    <td>
                        <input type="text" name="{{ $field }}[{{ $i }}][name]" maxlength="{{ $maxLength }}" aria-label="{{ $label }}">
                    </td>
                    <td>
                        <select name="{{ $field }}[{{ $i }}][grade]" aria-label="学年">
                            @for ($g = 1; $g <= $maxGrade; $g++)
                                <option value="{{ $g }}">{{ $g }}年</option>
                            @endfor
                        </select>
                    </td>
                    @if ($classrooms !== null)
                        <td>
                            @include('admin.years.partials.classroom-select', ['name' => "{$field}[{$i}][classroom_id]", 'selected' => null])
                        </td>
                    @endif
                </tr>
            @endfor
        </tbody>
    </table>
    @foreach (collect($errors->get($field.'*'))->flatten()->unique() as $message)
        <p class="ay-error">{{ $message }}</p>
    @endforeach
</div>