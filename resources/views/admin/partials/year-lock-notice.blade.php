{{-- 過去の年度を開いているときのお知らせ（生徒の一覧・フォーム・一斉追加で使う）
     使い方：@include('admin.partials.year-lock-notice', ['year' => $year]) --}}
@if ($year->isPast())
    @if ($year->isEditable())
        <p class="year-notice">
            {{ $year->label }}は過去の年度ですが、編集を許可しています。修正が終わったら<a href="{{ route('admin.years.index', ['year' => $year->year]) }}">年度の画面</a>で「読み取り専用に戻す」を押してください。
        </p>
    @else
        <p class="year-notice">
            {{ $year->label }}は過去の年度のため、読み取り専用です。修正するときは<a href="{{ route('admin.years.index', ['year' => $year->year]) }}">年度の画面</a>で編集を許可してください。
        </p>
    @endif
@endif