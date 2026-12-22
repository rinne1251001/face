{{-- 顔認証の画面に渡す、サーバーの設定（face-engine.js が、この id で読む。face-engine.js を使う画面には必ず入れる）
     data-min-real・data-min-live … なりすまし対策のしきい値（config/face.php の min_real・min_live） --}}
<div id="face-config" hidden data-min-real="{{ config()->float('face.min_real') }}" data-min-live="{{ config()->float('face.min_live') }}"></div>
