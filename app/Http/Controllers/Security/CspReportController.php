<?php

declare(strict_types=1);

namespace App\Http\Controllers\Security;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * CSP の違反の知らせを受け取って、ログに残す（POST /csp-report。config/security.php の csp.report）
 *   ブラウザは、Content-Security-Policy(-Report-Only) の report-uri に、違反の中身を JSON で送ってくる
 *   ログは logging.php の csp（storage/logs/csp-日付.log）。enforce にする前に、ここに違反が出なくなったかを見る
 *   だれでも送れる URL なので、セッション・CSRF を使わないルートにして（bootstrap/app.php）、回数と大きさを絞る
 *   残すのは、どの画面で・どの決まりに・何が引っかかったかだけ（送られてきたものをそのまま残さない）
 */
final class CspReportController
{
    // 受け取る大きさの上限（バイト）。ふつうの知らせは 1KB ほど
    private const MAX_BYTES = 16 * 1024;

    public function __invoke(Request $request): Response
    {
        $body = $request->getContent();
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return response()->noContent();
        }

        $data = json_decode($body, true);
        $report = is_array($data) && is_array($data['csp-report'] ?? null) ? $data['csp-report'] : null;
        if ($report === null) {
            return response()->noContent();
        }

        $field = static fn (string $key): ?string => is_scalar($report[$key] ?? null) ? mb_substr((string) $report[$key], 0, 500) : null;

        Log::channel('csp')->warning('CSP の違反', [
            'page' => $field('document-uri'),
            'directive' => $field('effective-directive') ?? $field('violated-directive'),
            'blocked' => $field('blocked-uri'),
            'source' => $field('source-file'),
            'line' => $field('line-number'),
            'disposition' => $field('disposition'), // enforce（止めた）か report（記録だけ）か
            'sample' => $field('script-sample'),
        ]);

        return response()->noContent();
    }
}
