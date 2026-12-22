{{-- 出席URLをコピーするボタン（一覧・編集の画面）
     $url   … コピーする URL
     $label … 読み上げ用の名前（例：国語 12/16（水）1限の出席URLをコピー）
     押すと、クリップボードに入れて、少しのあいだアイコンを ✓ にする（スクリプトは partials.copy-script。画面に1回だけ入れる） --}}
<button type="button" class="copy-button" data-copy="{{ $url }}" aria-label="{{ $label }}" title="URLをコピー">
    <span class="material-symbols-outlined" aria-hidden="true">content_copy</span>
</button>