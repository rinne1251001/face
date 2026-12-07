{{-- ページ送り（例：1 2 [3] 4 5 … 9）
     今のページの前後2ページずつと、最初と最後のページを出す。間が2ページ以上あくところは「…」にする
     使い方：@include('partials.pagination', ['paginator' => $students])（paginate() の結果を渡す。1ページだけなら何も出さない）
     data-ajax … 一覧が div data-ajax-list の中なら、押したときに ajax-list.js が一覧の部分だけを入れ替える
     id … 入れ替えたあとに、押したページ番号にフォーカスを戻すため（今のページは押せないので tabindex="-1" でフォーカスだけ受け取る） --}}
@if ($paginator->hasPages())
    @php
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        // 出すページの範囲（URL をいじって最後より後のページを開いたときは、最後のページのまわりを出す）
        $start = max(1, min($current, $last) - 2);
        $end = min($last, $current + 2);
        // 「…」で隠すのが1ページだけなら、「…」にしないで、そのページを出す（「1 … 3」より「1 2 3」のほうが分かりやすい）
        if ($start <= 3) {
            $start = 1;
        }
        if ($end >= $last - 2) {
            $end = $last;
        }
    @endphp
    <nav class="pagination" aria-label="ページ送り">
        @if ($start > 1)
            <a href="{{ $paginator->url(1) }}" id="page-1" data-ajax>1</a>
            <span>...</span>
        @endif
        @for ($page = $start; $page <= $end; $page++)
            @if ($page === $current)
                <span class="cur" id="page-{{ $page }}" tabindex="-1" aria-current="page">{{ $page }}</span>
            @else
                <a href="{{ $paginator->url($page) }}" id="page-{{ $page }}" data-ajax>{{ $page }}</a>
            @endif
        @endfor
        @if ($end < $last)
            <span>...</span>
            <a href="{{ $paginator->url($last) }}" id="page-{{ $last }}" data-ajax>{{ $last }}</a>
        @endif
    </nav>
@endif