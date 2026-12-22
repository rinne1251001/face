{{-- 「要確認」の印（needs_review。担当授業の出席一覧と、担任のクラスの表で共通）
     $attendance … 出席記録。マウスを乗せると、理由が出る（Attendance::reviewNote()）
       回線が切れていて、あとから届いた打刻 … 判定に使った時刻（端末でかざした・写した時刻）と、サーバーに届いた時刻
       手動で付けた出欠と食い違う打刻が、あとから届いた記録 ／ 入校証だけで記録した打刻
       出席URLで、同じ端末からほかの生徒の出席も記録された打刻 --}}
<span class="review-badge" title="{{ $attendance->reviewNote() }}">要確認</span>
