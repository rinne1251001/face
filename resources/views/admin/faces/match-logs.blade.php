@forelse ($logs as $log)
    <tr>
        <td>{{ $log->student?->name ?? '（なし）' }}</td>
        <td class="{{ $log->accepted ? 'ok' : 'error' }}">{{ $log->spoof ? 'なりすまし疑い' : ($log->accepted ? '本人と判定' : '不合格') }}</td>
        <td>{{ $log->similarity === null ? '-' : number_format($log->similarity, 3) }}</td>
        <td>{{ $log->margin === null ? '-' : number_format($log->margin, 3) }}</td>
        <td>{{ $log->real_score === null ? '-' : number_format($log->real_score, 2) }}</td>
        <td>{{ $log->live_score === null ? '-' : number_format($log->live_score, 2) }}</td>
        <td>@include('admin.partials.captured-time', ['log' => $log, 'format' => 'm/d H:i:s'])</td>
    </tr>
@empty
    <tr><td colspan="7">まだ照合ログがありません。</td></tr>
@endforelse