{{-- 遅れて届いた打刻（needs_review）の印（担当授業の出席一覧と、担任のクラスの表で共通）
     $attendance … 出席記録。マウスを乗せると、判定に使った時刻（端末でかざした・写した時刻）と、サーバーに届いた時刻が出る --}}
<span class="review-badge"
      title="回線が切れていて、あとから届いた打刻です（かざした・写した時刻 {{ $attendance->client_captured_at?->format('H:i:s') ?? '不明' }} ／ 届いた時刻 {{ $attendance->created_at?->format('H:i:s') ?? '不明' }}）。出欠が合っているか確かめてください。">要確認</span>
