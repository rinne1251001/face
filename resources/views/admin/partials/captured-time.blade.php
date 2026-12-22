{{-- かざした・写した時刻（照合ログの一覧・顔写真の画面の照合ログ・そっくりさん一覧で共通）
     $log    … 照合ログ（MatchLog）か、入校証のタッチの記録（CardRead）
     $format … 日時の形
     回線が切れていて、あとから届いた受付は、届いた時刻も出す（実際に起きた時刻と、サーバーに届いた時刻が違うため）
     captured_at がない記録（管理者の照合テスト・管理者の画面でのタッチ）は、記録した時刻（created_at）を出す --}}
{{ ($log->captured_at ?? $log->created_at)->format($format) }}
@if ($log->time_source === \App\Enums\TimeSource::ClientDelayed)
    <br><small>届いた時刻 {{ $log->created_at->format($format) }}</small>
@endif
